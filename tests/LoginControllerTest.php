<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class LoginControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.29']);
        $this->client->disableReboot();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $this->connection = $em->getConnection();
        $this->connection->beginTransaction();
        $em->createQuery('DELETE FROM '.AllowedIp::class)->execute();
        $em->persist(new AllowedIp('192.0.2.29'));

        $hasher = $container->get(UserPasswordHasherInterface::class);
        $user = (new User())->setUsername('login-test');
        $user->setPassword($hasher->hashPassword($user, 'password'));
        $em->persist($user);
        $em->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testLoginAndLogout(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorExists('input[name="_csrf_token"][data-controller="csrf-protection"][value="csrf-token"]');
        $this->client->submitForm('Sign in', ['_username' => 'login-test', '_password' => 'password']);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'login-test');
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

    public function testMissingLogoutTokenLeavesSessionAuthenticated(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['_username' => 'login-test', '_password' => 'password']);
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
        yield 'wrong password' => ['login-test', 'wrong', 'csrf-token'];
        yield 'invalid token' => ['login-test', 'password', 'invalid'];
    }
}
