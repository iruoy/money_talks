<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

final class UserRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private UserPasswordHasherInterface $hasher;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->hasher = $container->get(UserPasswordHasherInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testProviderLoadsUserByUsernameAndPersistsPasswordUpgrades(): void
    {
        $user = (new User())->setUsername('provider-test-user');
        $plaintext = 'initial test password';
        $user->setPassword($this->hasher->hashPassword($user, $plaintext));
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $provider = self::getContainer()->get(UserProviderInterface::class);
        $loaded = $provider->loadUserByIdentifier('provider-test-user');
        $this->assertInstanceOf(User::class, $loaded);
        $this->assertSame($user->getId(), $loaded->getId());
        $this->assertSame('provider-test-user', $loaded->getUserIdentifier());
        $this->assertSame(['ROLE_USER'], $loaded->getRoles());
        $this->assertNotSame($plaintext, $loaded->getPassword());
        $this->assertTrue($this->hasher->isPasswordValid($loaded, $plaintext));
        $this->assertStringNotContainsString((string) $loaded->getPassword(), serialize($loaded));

        $newHash = $this->hasher->hashPassword($loaded, $plaintext);
        $provider->upgradePassword($loaded, $newHash);
        $this->entityManager->clear();

        $reloaded = $provider->loadUserByIdentifier('provider-test-user');
        $this->assertInstanceOf(User::class, $reloaded);
        $this->assertSame($newHash, $reloaded->getPassword());
    }

    public function testDatabaseRejectsDuplicateUsernames(): void
    {
        $user = (new User())->setUsername('duplicate-test-user');
        $hash = $this->hasher->hashPassword($user, 'test password');
        $user->setPassword($hash);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $duplicate = (new User())->setUsername('duplicate-test-user')->setPassword($hash);
        $this->entityManager->persist($duplicate);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->entityManager->flush();
    }
}
