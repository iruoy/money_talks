<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\AddAllowedIpCommand;
use App\Command\ListAllowedIpCommand;
use App\Command\RemoveAllowedIpCommand;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

final class AllowedIpCommandsTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM allowed_ip');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    public function testAddListAndRemoveAddresses(): void
    {
        $add = new CommandTester(self::getContainer()->get(AddAllowedIpCommand::class));
        $list = new CommandTester(self::getContainer()->get(ListAllowedIpCommand::class));
        $remove = new CommandTester(self::getContainer()->get(RemoveAllowedIpCommand::class));

        $this->assertSame(Command::SUCCESS, $list->execute([]));
        $this->assertStringContainsString('empty', $list->getDisplay());
        foreach (['192.0.2.1', '2001:DB8::1', '198.51.100.42/24', '2001:db8:1234::42/48'] as $address) {
            $this->assertSame(Command::SUCCESS, $add->execute(['address' => $address]));
        }
        $this->assertSame(Command::FAILURE, $add->execute(['address' => '198.51.100.1/24']));
        $this->assertStringContainsString('already', $add->getDisplay());
        $this->assertSame(Command::SUCCESS, $list->execute([]));
        foreach (['192.0.2.1', '2001:db8::1', '198.51.100.0/24', '2001:db8:1234::/48'] as $address) {
            $this->assertStringContainsString($address, $list->getDisplay());
        }
        foreach (['192.0.2.1', '2001:db8::1', '198.51.100.3/24'] as $address) {
            $this->assertSame(Command::SUCCESS, $remove->execute(['address' => $address]));
            $this->assertStringNotContainsString('now empty', $remove->getDisplay());
        }
        $this->assertSame(Command::SUCCESS, $remove->execute(['address' => '2001:db8:1234::99/48']));
        $this->assertStringContainsString('now empty', $remove->getDisplay());
        $this->assertSame(Command::FAILURE, $remove->execute(['address' => '192.0.2.1']));
        $this->assertStringContainsString('not in the allowlist', $remove->getDisplay());
    }

    public function testInvalidAndMissingAddresses(): void
    {
        $container = self::getContainer();
        foreach ([$container->get(AddAllowedIpCommand::class), $container->get(RemoveAllowedIpCommand::class)] as $command) {
            $tester = new CommandTester($command);
            foreach (['bad', '192.0.2.1/33', '2001:db8::1/129', ''] as $address) {
                $this->assertSame(Command::FAILURE, $tester->execute(['address' => $address]));
                $this->assertStringContainsString('[ERROR]', $tester->getDisplay());
            }
            $application = new Application();
            $application->setAutoExit(false);
            $application->addCommand($command);
            $applicationTester = new ApplicationTester($application);
            $this->assertNotSame(Command::SUCCESS, $applicationTester->run(['command' => $command->getName()]));
            $this->assertStringContainsString('address', $applicationTester->getDisplay());
        }
    }
}
