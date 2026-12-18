<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ResetPasswordControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.51']);
        $this->client->disableReboot();
        $container = self::getContainer();
        $container->get('cache.rate_limiter')->clear();
        $em = $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $em->getConnection();
        $this->connection->beginTransaction();
        $em->createQuery('DELETE FROM '.AllowedIp::class)->execute();
        $em->persist(new AllowedIp('192.0.2.51'));
        $this->user = (new User())
            ->setUsername('recovery-test')
            ->setEmail('recovery-test@example.com');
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

    public function testResetPasswordController(): void
    {
        $this->client->request('GET', '/reset-password');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Send password reset email', [
            'reset_password_request_form[email]' => 'Recovery-Test@example.com',
        ]);
        self::assertResponseRedirects('/reset-password/check-email');
        self::assertQueuedMessageCount(1, 'async', SendEmailMessage::class);
        self::assertSame(1, self::consumeQueuedMessages('async'));
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertEmailAddressContains($message, 'to', 'recovery-test@example.com');
        $body = $message->getHtmlBody();
        self::assertIsString($body);
        self::assertSame(1, preg_match('#(/reset-password/reset/[a-zA-Z0-9]+)#', $body, $matches));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->request('GET', $matches[1]);
        self::assertResponseRedirects('/reset-password/reset');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Reset password', [
            'change_password_form[plainPassword][first]' => 'New password for recovery 42!',
            'change_password_form[plainPassword][second]' => 'New password for recovery 42!',
        ]);
        self::assertResponseRedirects('/login');

        $this->entityManager->clear();
        $user = self::getContainer()->get(UserRepository::class)->findOneByEmail('recovery-test@example.com');
        self::assertInstanceOf(User::class, $user);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($user, 'New password for recovery 42!'));
        self::assertSame(0, $this->entityManager->getRepository(ResetPasswordRequest::class)->count(['user' => $user]));
    }
}
