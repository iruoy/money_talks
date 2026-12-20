<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ChangeUserEmailCommand;
use App\Command\ChangeUserPasswordCommand;
use App\Command\CreateUserCommand;
use App\Command\DeleteUserCommand;
use App\Command\GrantAdminCommand;
use App\Command\ListUsersCommand;
use App\Command\RevokeAdminCommand;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\AccountManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserCommandsTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private UserRepository $repository;
    private UserPasswordHasherInterface $hasher;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->repository = $container->get(UserRepository::class);
        $this->hasher = $container->get(UserPasswordHasherInterface::class);
        $this->connection = $this->entityManager->getConnection();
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

    public function testCreateHashesPasswordAndListShowsOnlyUsernames(): void
    {
        $container = self::getContainer();
        $create = new CommandTester($container->get(CreateUserCommand::class));
        $list = new CommandTester($container->get(ListUsersCommand::class));
        $password = '  initial test password  ';

        $empty = $list->run();
        $this->assertSame(Command::SUCCESS, $empty->statusCode);
        $this->assertStringContainsString('No user accounts found.', $empty->getDisplay());

        $created = $create->run(['username' => 'zebra'], [$password, $password]);
        $this->assertSame(Command::SUCCESS, $created->statusCode);
        $this->assertStringNotContainsString($password, $created->getDisplay());
        $this->assertSame(Command::SUCCESS, $create->run(['username' => '<info>alice</info>'], [$password, $password])->statusCode);

        $this->entityManager->clear();
        $user = $this->repository->findOneBy(['username' => 'zebra']);
        $this->assertInstanceOf(User::class, $user);
        $this->assertNull($user->getEmail());
        $this->assertSame(['ROLE_USER'], $user->getRoles());
        $this->assertNotSame($password, $user->getPassword());
        $this->assertTrue($this->hasher->isPasswordValid($user, $password));

        $listed = $list->run();
        $this->assertSame(Command::SUCCESS, $listed->statusCode);
        $this->assertSame("<info>alice</info>\nzebra\n", $listed->getOutput(true));
        $this->assertStringNotContainsString((string) $user->getPassword(), $listed->getDisplay());

        $duplicate = $create->run(['username' => 'zebra'], interactive: false);
        $this->assertSame(Command::FAILURE, $duplicate->statusCode);
        $this->assertStringContainsString('already in use', $duplicate->getDisplay());
        $this->assertSame(2, $this->repository->count());
    }

    public function testBootstrapPromoteAndRevokeAdministrator(): void
    {
        $container = self::getContainer();
        $create = new CommandTester($container->get(CreateUserCommand::class));
        $grant = new CommandTester($container->get(GrantAdminCommand::class));
        $revoke = new CommandTester($container->get(RevokeAdminCommand::class));
        $password = 'administrator password';
        $arguments = ['username' => 'bootstrap'];
        $created = $create->run([...$arguments, '--admin' => true], [$password, $password]);
        $this->assertSame(Command::SUCCESS, $created->statusCode);
        $this->assertStringNotContainsString($password, $created->getDisplay());
        $this->entityManager->clear();
        $admin = $this->repository->findOneBy($arguments);
        $this->assertInstanceOf(User::class, $admin);
        $this->assertTrue($admin->isActive());
        $this->assertContains('ROLE_ADMIN', $admin->getRoles());
        $this->assertTrue($this->hasher->isPasswordValid($admin, $password));

        $alice = $this->saveUser('other password');
        $this->assertSame(Command::FAILURE, $grant->run(['username' => 'missing'])->statusCode);
        $this->assertSame(Command::SUCCESS, $grant->run(['username' => 'alice'])->statusCode);
        $this->assertContains('ROLE_ADMIN', $alice->getRoles());
        $this->assertSame(Command::FAILURE, $revoke->run($arguments, ['yes'], interactive: false)->statusCode);
        foreach ([[], [''], ['no'], ['yesterday']] as $answers) {
            $this->assertSame(Command::FAILURE, $revoke->run($arguments, $answers)->statusCode);
            $this->assertContains('ROLE_ADMIN', $admin->getRoles());
        }

        $this->assertSame(Command::SUCCESS, $revoke->run($arguments, ['yes'])->statusCode);
        $this->entityManager->refresh($admin);
        $this->assertSame(['ROLE_USER'], $admin->getRoles());
        $this->assertTrue($this->hasher->isPasswordValid($admin, $password));
    }

    public function testLastActiveAdministratorCannotBeRevokedDeletedOrDisabled(): void
    {
        $container = self::getContainer();
        $accounts = $container->get(AccountManager::class);
        $admin = $accounts->create('alice', 'password', admin: true);
        $other = $accounts->create('bob', 'password', admin: true);
        // Simulate an intervening change after both users were loaded.
        $this->connection->executeStatement('UPDATE "user" SET active = FALSE WHERE id = ?', [$other->getId()]);

        foreach ([$container->get(RevokeAdminCommand::class), $container->get(DeleteUserCommand::class)] as $command) {
            $result = (new CommandTester($command))->run(['username' => 'alice'], ['yes']);
            $this->assertSame(Command::FAILURE, $result->statusCode);
            $this->assertStringContainsString('last active administrator', $result->getDisplay());
        }

        $this->entityManager->refresh($admin);
        $this->assertContains('ROLE_ADMIN', $admin->getRoles());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('last active administrator');
        $accounts->edit($admin, $other, 'alice', null, admin: true, active: false);
    }

    public function testAccountEditsAndSelfProtection(): void
    {
        $accounts = self::getContainer()->get(AccountManager::class);
        $actor = $accounts->create('alice', 'password', admin: true);
        $user = $accounts->create('bob', 'password');
        $accounts->edit($user, $actor, 'bobby', 'Bobby@example.com', admin: true, active: false, password: 'changed');
        $this->entityManager->refresh($user);
        $this->assertSame('bobby', $user->getUsername());
        $this->assertSame('bobby@example.com', $user->getEmail());
        $this->assertContains('ROLE_ADMIN', $user->getRoles());
        $this->assertFalse($user->isActive());
        $this->assertTrue($this->hasher->isPasswordValid($user, 'changed'));
        $accounts->edit($user, $actor, 'bobby', null, admin: true, active: true);
        $this->assertNull($user->getEmail());
        $this->assertTrue($user->isActive());
        $this->assertTrue($this->hasher->isPasswordValid($user, 'changed'));

        try {
            $accounts->edit($actor, $actor, 'alice', null, admin: true, active: false);
            self::fail('Self-disablement should be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('cannot disable your own account', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('cannot delete your own account');
        $accounts->delete($actor, $actor);
    }

    public function testCreateRejectsInvalidInputWithoutPersisting(): void
    {
        $create = new CommandTester(self::getContainer()->get(CreateUserCommand::class));
        foreach (['', ' alice', str_repeat('a', 181), "alice\nbob"] as $username) {
            $this->assertSame(Command::FAILURE, $create->run(['username' => $username])->statusCode);
        }

        $arguments = ['username' => 'alice'];
        $nonInteractive = $create->run($arguments, ['unused password', 'unused password'], interactive: false);
        $this->assertSame(Command::FAILURE, $nonInteractive->statusCode);
        $this->assertStringContainsString('terminal is required', $nonInteractive->getDisplay());

        $empty = $create->run($arguments, ['']);
        $this->assertSame(Command::FAILURE, $empty->statusCode);
        $this->assertStringContainsString('must not be empty', $empty->getDisplay());

        $mismatch = $create->run($arguments, ['one password', 'other password']);
        $this->assertSame(Command::FAILURE, $mismatch->statusCode);
        $this->assertStringContainsString('do not match', $mismatch->getDisplay());
        $this->assertStringNotContainsString('one password', $mismatch->getDisplay());

        $aborted = $create->run($arguments, ['first password only']);
        $this->assertSame(Command::FAILURE, $aborted->statusCode);
        $this->assertSame(0, $this->repository->count());
    }

    public function testChangePasswordReplacesOnlyThePassword(): void
    {
        $container = self::getContainer();
        $oldPassword = 'old password';
        $newPassword = 'replacement test passphrase';
        $user = $this->saveUser($oldPassword);
        $change = new CommandTester($container->get(ChangeUserPasswordCommand::class));
        $arguments = ['username' => 'alice'];

        $missing = $change->run(['username' => 'missing']);
        $this->assertSame(Command::FAILURE, $missing->statusCode);
        $this->assertStringContainsString('not found', $missing->getDisplay());
        $this->assertSame(Command::FAILURE, $change->run($arguments, [$newPassword, $newPassword], interactive: false)->statusCode);
        $this->assertSame(Command::FAILURE, $change->run($arguments, [$newPassword, 'different'])->statusCode);
        $this->assertTrue($this->hasher->isPasswordValid($user, $oldPassword));

        $changed = $change->run($arguments, [$newPassword, $newPassword]);
        $this->assertSame(Command::SUCCESS, $changed->statusCode);
        $this->assertStringNotContainsString($newPassword, $changed->getDisplay());
        $this->entityManager->clear();

        $reloaded = $this->repository->findOneBy($arguments);
        $this->assertInstanceOf(User::class, $reloaded);
        $this->assertSame($user->getId(), $reloaded->getId());
        $this->assertNotSame($newPassword, $reloaded->getPassword());
        $this->assertTrue($this->hasher->isPasswordValid($reloaded, $newPassword));
        $this->assertFalse($this->hasher->isPasswordValid($reloaded, $oldPassword));
    }

    public function testCreateWithRecoveryEmailRejectsInvalidAndDuplicateAddresses(): void
    {
        $create = new CommandTester(self::getContainer()->get(CreateUserCommand::class));
        $password = 'test password';
        foreach (['', 'not-an-email', str_repeat('a', 250).'@example.com'] as $email) {
            $invalid = $create->run(['username' => 'alice', '--email' => $email], interactive: false);
            $this->assertSame(Command::FAILURE, $invalid->statusCode);
            $this->assertStringContainsString('Enter a valid recovery email address.', $invalid->getDisplay());
        }

        $created = $create->run(['username' => 'alice', '--email' => ' Alice+Recovery@EXAMPLE.COM '], [$password, $password]);
        $this->assertSame(Command::SUCCESS, $created->statusCode);
        $this->entityManager->clear();

        $alice = $this->repository->findOneBy(['username' => 'alice']);
        $this->assertInstanceOf(User::class, $alice);
        $this->assertSame('alice+recovery@example.com', $alice->getEmail());

        $duplicate = $create->run(['username' => 'bob', '--email' => 'ALICE+RECOVERY@example.com'], interactive: false);
        $this->assertSame(Command::FAILURE, $duplicate->statusCode);
        $this->assertStringContainsString('The recovery email address is already in use.', $duplicate->getDisplay());
        $this->assertSame(1, $this->repository->count());
    }

    public function testChangeRecoveryEmailValidatesAndUpdatesOnlyTheAddress(): void
    {
        $alice = $this->saveUser('test password');
        $hash = $alice->getPassword();
        $bob = (new User())->setUsername('bob')->setPassword('unused')->setEmail('bob@example.com');
        $this->entityManager->persist($bob);
        $this->entityManager->flush();
        $change = new CommandTester(self::getContainer()->get(ChangeUserEmailCommand::class));

        $missing = $change->run(['username' => 'missing', 'email' => 'alice@example.com']);
        $this->assertSame(Command::FAILURE, $missing->statusCode);
        $this->assertStringContainsString('User account not found.', $missing->getDisplay());
        $this->assertSame(Command::FAILURE, $change->run(['username' => 'alice', 'email' => 'invalid'])->statusCode);
        $this->assertSame(Command::SUCCESS, $change->run(['username' => 'alice', 'email' => 'first@example.com'])->statusCode);
        $duplicate = $change->run(['username' => 'alice', 'email' => ' BOB@example.COM ']);
        $this->assertSame(Command::FAILURE, $duplicate->statusCode);
        $this->assertStringContainsString('The recovery email address is already in use.', $duplicate->getDisplay());
        $this->assertSame('first@example.com', $alice->getEmail());

        $this->assertSame(Command::SUCCESS, $change->run(['username' => 'alice', 'email' => ' ALICE@example.COM '])->statusCode);
        $this->assertSame(Command::SUCCESS, $change->run(['username' => 'alice', 'email' => 'alice@example.com'])->statusCode);
        $this->entityManager->clear();

        $reloaded = $this->repository->findOneBy(['username' => 'alice']);
        $this->assertInstanceOf(User::class, $reloaded);
        $this->assertSame($alice->getId(), $reloaded->getId());
        $this->assertSame($hash, $reloaded->getPassword());
        $this->assertSame('alice@example.com', $reloaded->getEmail());
        $this->assertNull($this->repository->findOneByEmail('first@example.com'));
    }

    public function testDeleteRequiresAnAffirmativeAnswer(): void
    {
        $this->saveUser('test password');
        $delete = new CommandTester(self::getContainer()->get(DeleteUserCommand::class));
        $arguments = ['username' => 'alice'];

        $this->assertSame(Command::FAILURE, $delete->run($arguments, ['yes'], interactive: false)->statusCode);
        foreach ([[], [''], ['no'], ['yesterday']] as $answers) {
            $this->assertSame(Command::FAILURE, $delete->run($arguments, $answers)->statusCode);
            $this->assertSame(1, $this->repository->count());
        }

        $this->assertSame(Command::SUCCESS, $delete->run($arguments, ['yes'])->statusCode);
        $this->assertNull($this->repository->findOneBy($arguments));

        $missing = $delete->run($arguments, ['yes']);
        $this->assertSame(Command::FAILURE, $missing->statusCode);
        $this->assertStringContainsString('not found', $missing->getDisplay());
    }

    private function saveUser(string $password): User
    {
        $user = (new User())->setUsername('alice');
        $user->setPassword($this->hasher->hashPassword($user, $password));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
