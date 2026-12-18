<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\UpdateExchangeRatesCommand;
use App\ExchangeRate\ExchangeRateSynchronizer;
use App\ExchangeRate\FloatRates\FloatRatesClient;
use App\ExchangeRate\FloatRates\FloatRatesParser;
use App\ExchangeRate\LockedExchangeRateSynchronizer;
use App\Repository\ExchangeRateImport;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class UpdateExchangeRatesCommandTest extends KernelTestCase
{
    private const string LOCK_RESOURCE = 'app:exchange-rates:update';
    private const string INDEX = '<a href="/daily/usd.json">USD</a><a href="/daily/eur.json">EUR</a>';
    private const string USD = '{"eur":{"code":"EUR","name":"Euro","rate":0.9,"inverseRate":1.11,"date":"Sat, 19 Dec 2026 10:00:00 GMT"}}';
    private const string EUR = '{"usd":{"code":"USD","name":"US Dollar","rate":1.11,"inverseRate":0.9,"date":"Sat, 19 Dec 2026 10:00:00 GMT"}}';

    private LockFactory $lockFactory;
    private TestHandler $logs;

    protected function setUp(): void
    {
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->logs = new TestHandler();
    }

    public function testPrintsCountsAndReturnsFailureForPartialResults(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->beginTransaction();
        try {
            $partial = $this->tester(new MockHttpClient([
                new MockResponse(self::INDEX),
                new MockResponse(self::USD),
                new MockResponse('', ['http_code' => 404]),
            ]));

            $this->assertSame(Command::FAILURE, $partial->execute([]));
            $this->assertStringContainsString('Imported: 1, skipped: 0, failed: 1.', $partial->getDisplay());
            $this->assertTrue($this->logs->hasErrorThatContains('download failed'));
            $this->assertTrue($this->logs->hasErrorThatContains('synchronization reported failures'));

            $updated = $this->tester(new MockHttpClient([
                new MockResponse(self::INDEX),
                new MockResponse(self::USD),
                new MockResponse(self::EUR),
            ]));
            $this->assertSame(Command::SUCCESS, $updated->execute([]));
            $this->assertStringContainsString('Imported: 1, skipped: 0, failed: 0.', $updated->getDisplay());

            $repeat = $this->tester(new MockHttpClient([
                new MockResponse(self::INDEX),
                new MockResponse(self::USD),
                new MockResponse(self::EUR),
            ]));
            $this->assertSame(Command::SUCCESS, $repeat->execute([]));
            $this->assertStringContainsString('Imported: 0, skipped: 1, failed: 0.', $repeat->getDisplay());
        } finally {
            $connection->rollBack();
        }
    }

    public function testReportsDiscoveryFailure(): void
    {
        $tester = $this->tester(new MockHttpClient(new MockResponse('')));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('Imported: 0, skipped: 0, failed: 1.', $tester->getDisplay());
        $this->assertTrue($this->logs->hasErrorThatContains('discovery failed'));
    }

    public function testSkipsSynchronizationWhenLockIsHeld(): void
    {
        $lock = $this->lockFactory->createLock(self::LOCK_RESOURCE);
        $this->assertTrue($lock->acquire());
        try {
            $http = new MockHttpClient();
            $tester = $this->tester($http);

            $this->assertSame(75, $tester->execute([]));
            $this->assertStringContainsString('already running', $tester->getDisplay());
            $this->assertSame(0, $http->getRequestsCount());
            $this->assertTrue($lock->isAcquired());
        } finally {
            $lock->release();
        }
    }

    public function testHoldsLockDuringSyncAndReleasesItAfterAnException(): void
    {
        $probe = $this->lockFactory->createLock(self::LOCK_RESOURCE);
        $exception = new \RuntimeException('Unexpected failure');
        $tester = $this->tester(new MockHttpClient(function () use ($probe, $exception): never {
            $this->assertFalse($probe->acquire());

            throw $exception;
        }));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('synchronization aborted', $tester->getDisplay());
        $this->assertTrue($this->logs->hasErrorThatContains('synchronization aborted'));
        $this->assertSame($exception, $this->logs->getRecords()[0]->context['exception']);
        $this->assertTrue($probe->acquire());
        $probe->release();
    }

    private function tester(MockHttpClient $http): CommandTester
    {
        $container = self::getContainer();
        $logger = new Logger('test', [$this->logs]);
        $synchronizer = new ExchangeRateSynchronizer(
            new FloatRatesClient($http, 'https://rates.example'),
            new FloatRatesParser(
                $container->get(DenormalizerInterface::class),
                $container->get(ValidatorInterface::class),
            ),
            new ExchangeRateImport($container->get(Connection::class), $logger),
            new MockClock('2026-12-19 10:01:00 UTC'),
            $logger,
        );

        return new CommandTester(new UpdateExchangeRatesCommand(new LockedExchangeRateSynchronizer($synchronizer, $this->lockFactory), $logger));
    }
}
