<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\User;
use App\Repository\UserRepository;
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

    public function testRecoveryEmailLookupNormalizesAddressesAndIgnoresInvalidInput(): void
    {
        $user = (new User())->setUsername('recovery-user')->setPassword('unused')->setEmail(' Recovery@EXAMPLE.COM ');
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $repository = self::getContainer()->get(UserRepository::class);
        $found = $repository->findOneByEmail(' RECOVERY@example.com ');
        $this->assertInstanceOf(User::class, $found);
        $this->assertSame($user->getId(), $found->getId());
        $this->assertSame('recovery@example.com', $found->getEmail());
        $this->assertNull($repository->findOneByEmail('nobody@example.com'));
        $this->assertNull($repository->findOneByEmail(''));
        $this->assertNull($repository->findOneByEmail('not-an-email'));
    }

    public function testRecoveryEmailMustBeUsableInBrowserEmailInputs(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new User())->setEmail('"alice"@example.com');
    }

    public function testDatabaseRejectsDuplicateRecoveryEmails(): void
    {
        $user = (new User())->setUsername('first-user')->setPassword('unused')->setEmail('duplicate@example.com');
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $duplicate = (new User())->setUsername('second-user')->setPassword('unused')->setEmail(' DUPLICATE@EXAMPLE.COM ');
        $this->entityManager->persist($duplicate);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->entityManager->flush();
    }
}
