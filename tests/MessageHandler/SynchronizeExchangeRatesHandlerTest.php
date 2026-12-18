<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\ExchangeRate\ExchangeRateSynchronizer;
use App\ExchangeRate\FloatRates\FloatRatesClient;
use App\ExchangeRate\FloatRates\FloatRatesParser;
use App\ExchangeRate\LockedExchangeRateSynchronizer;
use App\Message\SynchronizeExchangeRates;
use App\MessageHandler\SynchronizeExchangeRatesHandler;
use App\Repository\ExchangeRateImport;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SynchronizeExchangeRatesHandlerTest extends KernelTestCase
{
    private const string INDEX = '<a href="/daily/usd.json">USD</a><a href="/daily/eur.json">EUR</a>';
    private const string USD = '{"eur":{"code":"EUR","name":"Euro","rate":0.9,"inverseRate":1.11,"date":"Sat, 19 Dec 2026 10:00:00 GMT"}}';
    private LockFactory $locks;
    private TestHandler $logs;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->locks = new LockFactory(new InMemoryStore());
        $this->logs = new TestHandler();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testSuccessAndPartialFailureAreVisibleToMessenger(): void
    {
        $success = new MockHttpClient([new MockResponse(self::INDEX), new MockResponse(self::USD), new MockResponse('{"usd":{"code":"USD","name":"US Dollar","rate":1.11,"inverseRate":0.9,"date":"Sat, 19 Dec 2026 10:00:00 GMT"}}')]);
        $this->bus($success)->dispatch(new SynchronizeExchangeRates());
        $this->assertSame(3, $success->getRequestsCount());

        $failure = new MockHttpClient([new MockResponse(self::INDEX), new MockResponse(self::USD), new MockResponse('', ['http_code' => 404])]);
        try {
            $this->bus($failure)->dispatch(new SynchronizeExchangeRates());
            self::fail('A partial failure must reach Messenger.');
        } catch (HandlerFailedException $exception) {
            $this->assertStringContainsString('failed: 1', $exception->getMessage());
            $this->assertTrue($this->logs->hasErrorThatContains('Scheduled exchange rate synchronization failed'));
        }
    }

    public function testContentionDoesNotFetchAndIsReported(): void
    {
        $lock = $this->locks->createLock('app:exchange-rates:update');
        $this->assertTrue($lock->acquire());
        $http = new MockHttpClient();
        try {
            $this->bus($http)->dispatch(new SynchronizeExchangeRates());
            self::fail('Lock contention must reach Messenger.');
        } catch (HandlerFailedException $exception) {
            $this->assertStringContainsString('already running', $exception->getMessage());
            $this->assertSame(0, $http->getRequestsCount());
            $this->assertTrue($this->logs->hasErrorThatContains('Scheduled exchange rate synchronization failed'));
        } finally {
            $lock->release();
        }
    }

    public function testUnexpectedFailureReleasesLockAndIsReported(): void
    {
        $probe = $this->locks->createLock('app:exchange-rates:update');
        $http = new MockHttpClient(function () use ($probe): never {
            $this->assertFalse($probe->acquire());
            throw new \RuntimeException('Unexpected failure');
        });
        try {
            $this->bus($http)->dispatch(new SynchronizeExchangeRates());
            self::fail('An exception must reach Messenger.');
        } catch (HandlerFailedException $exception) {
            $this->assertStringContainsString('Unexpected failure', $exception->getMessage());
            $this->assertTrue($this->logs->hasErrorThatContains('Scheduled exchange rate synchronization failed'));
            $this->assertTrue($probe->acquire());
            $probe->release();
        }
    }

    private function bus(MockHttpClient $http): MessageBus
    {
        $logger = new Logger('test', [$this->logs]);
        $synchronizer = new ExchangeRateSynchronizer(
            new FloatRatesClient($http, 'https://rates.example'),
            new FloatRatesParser(self::getContainer()->get(DenormalizerInterface::class), self::getContainer()->get(ValidatorInterface::class)),
            new ExchangeRateImport($this->connection, $logger),
            new MockClock('2026-12-19 10:01:00 UTC'),
            $logger,
        );
        $handler = new SynchronizeExchangeRatesHandler(new LockedExchangeRateSynchronizer($synchronizer, $this->locks), $logger);

        return new MessageBus([new HandleMessageMiddleware(new HandlersLocator([SynchronizeExchangeRates::class => [$handler]]))]);
    }
}
