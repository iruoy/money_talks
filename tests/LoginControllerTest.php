<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\User;
use App\Security\AccountManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

final class LoginControllerTest extends WebTestCase
{
    private const array CROSS_ORIGIN = [
        'HTTP_ORIGIN' => 'https://other.example',
        'HTTP_REFERER' => 'https://other.example/form',
    ];

    private KernelBrowser $client;
    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.29']);
        $this->client->disableReboot();
        $container = self::getContainer();
        $container->get('cache.rate_limiter')->clear();
        $em = $container->get(EntityManagerInterface::class);
        $this->entityManager = $em;
        $this->connection = $em->getConnection();
        $this->connection->beginTransaction();
        $em->createQuery('DELETE FROM '.AllowedIp::class)->execute();
        $em->persist(new AllowedIp('192.0.2.29'));

        $hasher = $container->get(UserPasswordHasherInterface::class);
        $em->createQuery('DELETE FROM '.User::class.' u WHERE u.username = :username')->setParameter('username', 'alice')->execute();
        $this->user = (new User())->setUsername('alice');
        $this->user->setPassword($hasher->hashPassword($this->user, 'password'));
        $em->persist($this->user);
        $em->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    #[DataProvider('recoveryEmails')]
    public function testLoginAndLogout(?string $email): void
    {
        $this->user->setEmail($email);
        $this->entityManager->flush();

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorExists('input[name="_csrf_token"][data-controller="csrf-protection"][value="csrf-token"]');
        self::assertSelectorExists('input[type="checkbox"][name="_remember_me"]:not([checked])');
        $this->client->submitForm('Sign in', ['_username' => 'alice', '_password' => 'password']);
        self::assertResponseRedirects('/');
        $this->assertNull($this->client->getCookieJar()->get('REMEMBERME'));
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'alice');
        self::assertSelectorExists('form[action="/logout"][method="post"] input[name="_csrf_token"][data-controller="csrf-protection"][value="csrf-token"]');
        $sessionId = $this->client->getRequest()->getSession()->getId();

        $this->client->request('GET', '/logout');
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        $this->client->request('GET', '/');
        $this->client->submitForm('Sign out');
        self::assertResponseRedirects('/login');
        $this->assertNotSame($sessionId, $this->client->getRequest()->getSession()->getId());
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function recoveryEmails(): iterable
    {
        yield 'without recovery email' => [null];
        yield 'with recovery email' => ['alice@example.com'];
    }

    public function testRecoveryEmailDoesNotReplaceUsernameForLogin(): void
    {
        $this->user->setEmail('alice@example.com');
        $this->entityManager->flush();

        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['_username' => 'alice@example.com', '_password' => 'password']);
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextSame('[role="alert"]', 'Invalid credentials.');
    }

    public function testAnonymousAndRegularUsersCannotAccessThePortal(): void
    {
        $this->assertPortalDenied(Response::HTTP_FOUND);

        $this->assertSame(['ROLE_USER'], $this->user->getRoles());
        $this->client->loginUser($this->user);
        $this->assertPortalDenied(Response::HTTP_FORBIDDEN);
    }

    public function testAdminCannotAccessThePortalFromADisallowedIp(): void
    {
        $this->user->setRoles(['ROLE_ADMIN']);
        $this->entityManager->flush();
        $this->client->loginUser($this->user);
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.30');
        $this->assertPortalDenied(Response::HTTP_FORBIDDEN);
    }

    public function testRememberedAdminMustSignInAgain(): void
    {
        $this->user->setRoles(['ROLE_ADMIN']);
        $this->entityManager->flush();
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['_username' => 'alice', '_password' => 'password', '_remember_me' => true]);
        $jar = $this->client->getCookieJar();
        $cookie = $jar->get('REMEMBERME');
        $this->assertInstanceOf(Cookie::class, $cookie);
        $jar->clear();
        $jar->set($cookie);

        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('header a[href="/admin"]');
        $this->assertPortalDenied(Response::HTTP_FOUND);
        $this->client->followRedirect();
        $this->client->submitForm('Sign in', ['_username' => 'alice', '_password' => 'password']);
        self::assertResponseRedirects('/admin/users');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody', 'alice');
    }

    public function testDisabledAccountLosesSessionAndCannotSignInAgain(): void
    {
        $this->user->setRoles(['ROLE_ADMIN']);
        $this->entityManager->flush();
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['_username' => 'alice', '_password' => 'password', '_remember_me' => true]);
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $jar = $this->client->getCookieJar();
        $cookie = $jar->get('REMEMBERME');
        $this->assertInstanceOf(Cookie::class, $cookie);

        $this->connection->executeStatement('UPDATE "user" SET active = FALSE WHERE id = ?', [$this->user->getId()]);
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/login');
        $jar->clear();
        $jar->set($cookie);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->client->submitForm('Sign in', ['_username' => 'alice', '_password' => 'password']);
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextSame('[role="alert"]', 'Invalid credentials.');
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testRememberMeRequiresANewLoginAfterPasswordChange(): void
    {
        $this->client->request('GET', 'https://localhost/login');
        $this->client->submitForm('Sign in', ['_username' => 'alice', '_password' => 'password', '_remember_me' => true]);
        self::assertResponseRedirects('/');
        $jar = $this->client->getCookieJar();
        $cookie = $jar->get('REMEMBERME');
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertGreaterThan(time(), (int) $cookie->getExpiresTime());

        $jar->clear();
        $jar->set($cookie);
        $this->client->request('GET', 'https://localhost/', server: ['REMOTE_ADDR' => '192.0.2.30']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('GET', 'https://localhost/');
        self::assertSelectorTextContains('h1', 'alice');

        $accounts = self::getContainer()->get(AccountManager::class);
        $admin = $accounts->create('login-test-admin', 'password', admin: true);
        $user = $this->entityManager->find(User::class, $this->user->getId());
        $this->assertInstanceOf(User::class, $user);
        $accounts->edit($user, $admin, 'alice', null, admin: false, active: true, password: 'new password');

        $jar->clear();
        $jar->set($cookie);
        $this->client->request('GET', 'https://localhost/');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->client->submitForm('Sign in', ['_username' => 'alice', '_password' => 'new password', '_remember_me' => true]);
        self::assertResponseRedirects('/');
        $replacement = $jar->get('REMEMBERME');
        $this->assertInstanceOf(Cookie::class, $replacement);
        $jar->clear();
        $jar->set($replacement);
        $this->client->request('GET', 'https://localhost/');
        self::assertSelectorTextContains('h1', 'alice');
        $this->client->submitForm('Sign out');
        $this->assertNull($jar->get('REMEMBERME'));
    }

    public function testRepeatedFailuresThrottleEvenCorrectCredentials(): void
    {
        $this->client->request('GET', '/login');
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->client->submitForm('Sign in', ['_username' => 'alice', '_password' => 'wrong']);
            self::assertResponseRedirects('/login');
            $this->client->followRedirect();
        }

        $this->client->submitForm('Sign in', ['_username' => 'alice', '_password' => 'password']);
        self::assertResponseRedirects('/login');
        $error = $this->client->getRequest()->getSession()->get(SecurityRequestAttributes::AUTHENTICATION_ERROR);
        $this->assertInstanceOf(TooManyLoginAttemptsAuthenticationException::class, $error);
    }

    public function testCrossOriginLoginLeavesSessionAnonymous(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', [
            '_username' => 'alice',
            '_password' => 'password',
        ], serverParameters: self::CROSS_ORIGIN);
        $this->assertLoginRejectedByCsrf();
    }

    public function testCrossOriginLogoutLeavesSessionAuthenticated(): void
    {
        $this->client->loginUser($this->user);
        $this->client->request('GET', '/');
        $this->client->submitForm('Sign out', serverParameters: self::CROSS_ORIGIN);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('h1', 'alice');
    }

    public function testDoubleSubmitRequiresMatchingCookieForLoginAndLogout(): void
    {
        $token = str_repeat('a', 24);
        $credentials = ['_username' => 'alice', '_password' => 'password'];
        $this->client->request('GET', '/login');
        $this->client->getCookieJar()->set(new Cookie('csrf-token_'.$token, 'csrf-token'));
        // BrowserKit otherwise supplies a same-origin Referer from the previous request.
        $this->client->getHistory()->clear();
        $this->client->submitForm('Sign in', $credentials + ['_csrf_token' => str_repeat('b', 24)]);
        $this->assertLoginRejectedByCsrf();

        $this->client->followRedirect();
        $this->client->getHistory()->clear();
        $this->client->submitForm('Sign in', $credentials + ['_csrf_token' => $token]);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        $logoutToken = str_repeat('c', 24);
        $this->client->getCookieJar()->set(new Cookie('csrf-token_'.$logoutToken, 'csrf-token'));
        $this->client->getHistory()->clear();
        $this->client->submitForm('Sign out', ['_csrf_token' => str_repeat('d', 24)]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('h1', 'alice');

        $this->client->getHistory()->clear();
        $this->client->submitForm('Sign out', ['_csrf_token' => $logoutToken]);
        self::assertResponseRedirects('/login');
    }

    public function testMissingLogoutTokenLeavesSessionAuthenticated(): void
    {
        $this->client->loginUser($this->user);
        $this->client->request('POST', '/logout');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
    }

    #[DataProvider('invalidLogins')]
    public function testLoginFailureIsGeneric(string $username, string $password, string $token): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', [
            '_username' => $username,
            '_password' => $password,
            '_csrf_token' => $token,
        ]);
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextSame('[role="alert"]', 'Invalid credentials.');
        self::assertInputValueSame('_username', $username);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidLogins(): iterable
    {
        yield 'unknown username' => ['unknown', 'password', 'csrf-token'];
        yield 'wrong password' => ['alice', 'wrong', 'csrf-token'];
        yield 'invalid token' => ['alice', 'password', 'invalid'];
    }

    private function assertPortalDenied(int $status): void
    {
        foreach ([
            'POST' => [
                '/_components/Admin%3ADashboard/synchronize',
                '/_components/Admin:Users/save',
                '/_components/Admin:Users/_batch',
                '/_components/Admin:AllowedIps/save',
                '/_components/Admin:AllowedIps/confirmRemoval',
                '/_components/Admin:ExchangeRates/selectPair',
                '/_components/Admin:ExchangeRateHistory/switchDirection',
                '/_components/Admin:Synchronizations/next',
            ],
            'GET' => [
                '/_components/Admin%3ADashboard',
                '/_components/Admin%3AUsers',
                '/_components/Admin%3AAllowedIps',
                '/_components/Admin%3AIpChecker',
                '/_components/Admin%3AExchangeRates',
                '/_components/Admin%3AExchangeRateHistory',
                '/_components/Admin%3ASynchronizations',
                '/admin',
                '/admin/allowed-ips',
                '/admin/exchange-rates',
                '/admin/synchronizations',
                '/admin/users',
            ],
        ] as $method => $paths) {
            foreach ($paths as $path) {
                $this->client->request($method, $path);
                if (Response::HTTP_FOUND === $status) {
                    self::assertResponseRedirects('/login', $status, $path);
                } else {
                    self::assertResponseStatusCodeSame($status, $path);
                }
            }
        }
        self::assertQueuedMessageCount(0, 'async');
    }

    private function assertLoginRejectedByCsrf(): void
    {
        self::assertResponseRedirects('/login');
        $error = $this->client->getRequest()->getSession()->get(SecurityRequestAttributes::AUTHENTICATION_ERROR);
        $this->assertInstanceOf(InvalidCsrfTokenException::class, $error);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }
}
