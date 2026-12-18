<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ChangeUserPasswordCommand;
use App\Command\CreateUserCommand;
use App\Command\DeleteUserCommand;
use App\Command\ListUsersCommand;
use App\Entity\User;
use App\Repository\UserRepository;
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
