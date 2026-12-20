<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\AccountManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AccountManagerTest extends KernelTestCase
{
    private Connection $connection;
    private AccountManager $accounts;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->accounts = $container->get(AccountManager::class);
        $this->connection = $container->get(EntityManagerInterface::class)->getConnection();
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM "user"');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** @param 'revoke'|'disable'|'delete' $action */
    #[TestWith(['revoke'])]
    #[TestWith(['disable'])]
    #[TestWith(['delete'])]
    public function testLastAdministratorIsProtectedAfterAnotherAccountIsDisabled(string $action): void
    {
        $admin = $this->accounts->create('alice', 'password', admin: true);
        $other = $this->accounts->create('bob', 'password', admin: true);
        // Simulate an intervening change after both users were loaded.
        $this->connection->executeStatement('UPDATE "user" SET active = FALSE WHERE id = ?', [$other->getId()]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('last active administrator');
        match ($action) {
            'revoke' => $this->accounts->edit($admin, $other, 'alice', null, admin: false, active: true),
            'disable' => $this->accounts->edit($admin, $other, 'alice', null, admin: true, active: false),
            'delete' => $this->accounts->delete($admin, $other),
        };
    }

    public function testAccountEditsPreserveThePasswordUnlessReplaced(): void
    {
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $actor = $this->accounts->create('alice', 'password', admin: true);
        $user = $this->accounts->create('bob', '  original password  ');
        $this->assertTrue($hasher->isPasswordValid($user, '  original password  '));
        $this->accounts->edit($user, $actor, 'bobby', ' Bobby@example.com ', admin: true, active: false, password: 'changed');
        $this->assertSame('bobby', $user->getUsername());
        $this->assertSame('bobby@example.com', $user->getEmail());
        $this->assertContains('ROLE_ADMIN', $user->getRoles());
        $this->assertFalse($user->isActive());
        $this->assertTrue($hasher->isPasswordValid($user, 'changed'));
        $hash = $user->getPassword();
        $this->accounts->edit($user, $actor, 'bobby', null, admin: true, active: true);
        $this->assertNull($user->getEmail());
        $this->assertTrue($user->isActive());
        $this->assertSame($hash, $user->getPassword());
    }

    #[DataProvider('invalidAccounts')]
    public function testCreateRejectsInvalidInput(string $username, string $password, ?string $email = null): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->accounts->create($username, $password, $email);
    }

    /** @return iterable<string, array{string, string, 2?: string}> */
    public static function invalidAccounts(): iterable
    {
        yield 'empty username' => ['', 'password'];
        yield 'leading space' => [' alice', 'password'];
        yield 'long username' => [str_repeat('a', 181), 'password'];
        yield 'control character' => ["alice\nbob", 'password'];
        yield 'empty password' => ['alice', ''];
        yield 'long password' => ['alice', str_repeat('a', 4097)];
        yield 'empty email' => ['alice', 'password', ''];
        yield 'invalid email' => ['alice', 'password', 'not-an-email'];
        yield 'long email' => ['alice', 'password', str_repeat('a', 250).'@example.com'];
    }
}
