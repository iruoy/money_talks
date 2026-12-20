<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\ChangeUserEmailCommand;
use App\Command\ChangeUserPasswordCommand;
use App\Entity\AllowedIp;
use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ResetPasswordControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string EMAIL = 'recovery-test@example.com';
    private const string NEW_PASSWORD = 'New password for recovery 42!';
    private const string ORIGIN = 'https://localhost';

    private KernelBrowser $client;
    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.51', 'HTTPS' => 'on']);
        $this->client->disableReboot();
        $container = self::getContainer();
        $container->get('cache.rate_limiter')->clear();
        $em = $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $em->getConnection();
        $this->connection->beginTransaction();
        $em->createQuery('DELETE FROM '.AllowedIp::class)->execute();
        $em->persist(new AllowedIp('192.0.2.51'));
        $em->persist(new AllowedIp('192.0.2.52'));
        $this->user = (new User())
            ->setUsername('recovery-test')
            ->setEmail(self::EMAIL);
        $hasher = $container->get(UserPasswordHasherInterface::class);
        $this->user->setPassword($hasher->hashPassword($this->user, 'old password'));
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

    public function testResetReplacesLoginPasswordAndRevokesRememberMe(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['_username' => 'recovery-test', '_password' => 'old password', '_remember_me' => true]);
        self::assertResponseRedirects('/');
        $jar = $this->client->getCookieJar();
        $cookie = $jar->get('REMEMBERME');
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertTrue($cookie->isSecure());
        $jar->clear();
        $jar->set($cookie);
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('h1', 'recovery-test');
        $jar->clear();

        $link = $this->requestLink();
        $this->openLink($link);
        $this->submitPassword();
        self::assertResponseRedirects('/login');
        $this->assertSame(0, $this->entityManager->getRepository(ResetPasswordRequest::class)->count(['user' => $this->user]));
        $this->assertLinkRejected($link, self::NEW_PASSWORD);

        $jar->clear();
        $jar->set($cookie);
        $this->client->request('GET', '/');
        $this->assertTrue($this->client->getRequest()->cookies->has('REMEMBERME'));
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->client->submitForm('Sign in', ['_username' => 'recovery-test', '_password' => 'old password']);
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->client->submitForm('Sign in', ['_username' => 'recovery-test', '_password' => self::NEW_PASSWORD]);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'recovery-test');
    }

    public function testTamperedLinkCannotChangePassword(): void
    {
        $link = $this->requestLink();
        $link[-1] = 'a' === $link[-1] ? 'b' : 'a';
        $this->assertLinkRejected($link, 'old password');
    }

    public function testLinkExpiresEvenWhenFormIsAlreadyOpen(): void
    {
        $clock = self::mockTime();
        $link = $this->requestLink();
        $clock->sleep(3599);
        $this->openLink($link);
        $clock->sleep(1);
        $this->submitPassword();
        self::assertResponseRedirects('/reset-password');
        $this->assertLinkRejected($link, 'old password');
    }

    public function testAdministratorChangingEmailRevokesLink(): void
    {
        $link = $this->requestLink();
        $command = new CommandTester(self::getContainer()->get(ChangeUserEmailCommand::class));
        $result = $command->run(['username' => 'recovery-test', 'email' => 'updated@example.com']);
        $this->assertSame(Command::SUCCESS, $result->statusCode);
        $this->assertLinkRejected($link, 'old password');
    }

    public function testAdministratorChangingPasswordRevokesLink(): void
    {
        $link = $this->requestLink();
        $command = new CommandTester(self::getContainer()->get(ChangeUserPasswordCommand::class));
        $result = $command->run(['username' => 'recovery-test'], ['admin password', 'admin password']);
        $this->assertSame(Command::SUCCESS, $result->statusCode);
        $this->assertLinkRejected($link, 'admin password');
    }

    public function testUnknownAndAccountThrottledRequestsLookLikeSuccessfulRequests(): void
    {
        $clock = self::mockTime();
        $confirmation = $this->requestReset('Recovery-Test@example.com');
        $firstLink = $this->readLink();
        $this->assertStringNotContainsString(self::EMAIL, strtolower($confirmation));

        $this->assertSame($confirmation, $this->requestReset('unknown@example.com'));
        self::assertQueuedMessageCount(0, 'async');
        $clock->sleep(3599);
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.52');
        $this->assertSame($confirmation, $this->requestReset(self::EMAIL));
        self::assertQueuedMessageCount(0, 'async');
        $clock->sleep(1);
        $this->assertSame($confirmation, $this->requestReset(self::EMAIL));
        $this->assertNotSame($firstLink, $this->readLink(1));
    }

    public function testEmailShapedUsernameDoesNotEnableRecovery(): void
    {
        $this->user->setUsername(self::EMAIL)->setEmail(null);
        $this->entityManager->flush();
        $this->assertSame($this->requestReset('unknown@example.com'), $this->requestReset(self::EMAIL));
        self::assertQueuedMessageCount(0, 'async');
        self::assertEmailCount(0);
        $this->assertSame(0, $this->entityManager->getRepository(ResetPasswordRequest::class)->count(['user' => $this->user]));
    }

    public function testIpLimitCountsUnknownAddressesAndDoesNotBlockOtherIps(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->requestReset("unknown$i@example.com");
        }
        $blocked = $this->requestReset(self::EMAIL);
        self::assertQueuedMessageCount(0, 'async');
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.52');
        $this->assertSame($blocked, $this->requestReset(self::EMAIL));
        $this->readLink();
    }

    public function testBlockedIpCannotAccessRecoveryRoutes(): void
    {
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.53');
        foreach (['/reset-password', '/reset-password/check-email', '/reset-password/reset', '/reset-password/reset/token'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
        foreach (['/reset-password', '/reset-password/reset'] as $path) {
            $this->client->request('POST', $path);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
    }

    public function testCrossOriginFormsAreRejectedWithoutConsumingTheLink(): void
    {
        $this->client->request('GET', '/reset-password');
        $this->client->submitForm('Send password reset email', [
            'reset_password_request_form[email]' => self::EMAIL,
        ], serverParameters: ['HTTP_ORIGIN' => 'https://other.example', 'HTTP_REFERER' => 'https://other.example/']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertQueuedMessageCount(0, 'async');

        $this->openLink($this->requestLink());
        $this->submitPassword(origin: 'https://other.example');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertPassword('old password');
        $this->submitPassword();
        self::assertResponseRedirects('/login');
    }

    #[DataProvider('invalidPasswords')]
    public function testInvalidPasswordLeavesLinkUsable(string $password, string $confirmation): void
    {
        $this->openLink($this->requestLink());
        $this->submitPassword($password, $confirmation);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertPassword('old password');
        $this->submitPassword();
        self::assertResponseRedirects('/login');
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidPasswords(): iterable
    {
        yield 'blank' => ['', ''];
        yield 'short' => ['a91!bC38#', 'a91!bC38#'];
        yield 'weak' => ['aaaaaaaaaaaaaaaa', 'aaaaaaaaaaaaaaaa'];
        yield 'mismatch' => [self::NEW_PASSWORD, 'Different password 42!'];
        $tooLong = str_repeat('é', 2048).'!';
        yield 'too many bytes' => [$tooLong, $tooLong];
    }

    private function requestReset(string $email): string
    {
        $origin = 'https://untrusted.example';
        $this->client->request('GET', $origin.'/reset-password');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Send password reset email', [
            'reset_password_request_form[email]' => $email,
        ], serverParameters: ['HTTP_ORIGIN' => $origin]);
        self::assertResponseRedirects('/reset-password/check-email');
        $page = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        return $page->filter('body')->text();
    }

    private function requestLink(): string
    {
        $this->requestReset('Recovery-Test@example.com');

        return $this->readLink();
    }

    private function readLink(int $index = 0): string
    {
        self::assertQueuedMessageCount(1, 'async', SendEmailMessage::class);
        $this->assertSame(1, self::consumeQueuedMessages('async'));
        self::assertEmailCount($index + 1);
        $message = self::getMailerMessage($index);
        $this->assertInstanceOf(Email::class, $message);
        $this->assertCount(1, $message->getTo());
        $this->assertSame(self::EMAIL, $message->getTo()[0]->getAddress());
        $body = $message->getHtmlBody();
        $this->assertIsString($body);
        $trusted = $_SERVER['DEFAULT_URI'] ?? $_ENV['DEFAULT_URI'];
        $this->assertIsString($trusted);
        $this->assertSame(1, preg_match('#href="'.preg_quote(rtrim($trusted, '/'), '#').'(/reset-password/reset/[a-zA-Z0-9]+)"#', $body, $matches));

        return $matches[1];
    }

    private function openLink(string $link): void
    {
        $this->client->request('GET', self::ORIGIN.$link);
        self::assertResponseRedirects('/reset-password/reset');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function submitPassword(string $password = self::NEW_PASSWORD, string $confirmation = self::NEW_PASSWORD, string $origin = self::ORIGIN): void
    {
        $this->client->submitForm('Reset password', [
            'change_password_form[plainPassword][first]' => $password,
            'change_password_form[plainPassword][second]' => $confirmation,
        ], serverParameters: ['HTTP_ORIGIN' => $origin, 'HTTP_REFERER' => $origin.'/']);
    }

    private function assertLinkRejected(string $link, string $unchangedPassword): void
    {
        $this->client->request('GET', self::ORIGIN.$link);
        self::assertResponseRedirects('/reset-password/reset');
        $this->client->followRedirect();
        self::assertResponseRedirects('/reset-password');
        $this->client->followRedirect();
        self::assertSelectorExists('[role="alert"]');

        $this->client->request('GET', self::ORIGIN.$link);
        $this->client->request('POST', '/reset-password/reset', [
            'change_password_form' => [
                'plainPassword' => ['first' => 'Another new password 73!', 'second' => 'Another new password 73!'],
                '_token' => 'csrf-token',
            ],
        ], server: ['HTTP_ORIGIN' => self::ORIGIN]);
        self::assertResponseRedirects('/reset-password');
        $this->assertPassword($unchangedPassword);
    }

    private function assertPassword(string $password): void
    {
        $this->entityManager->clear();
        $user = $this->entityManager->find(User::class, $this->user->getId());
        $this->assertInstanceOf(User::class, $user);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertTrue($hasher->isPasswordValid($user, $password));
    }
}
