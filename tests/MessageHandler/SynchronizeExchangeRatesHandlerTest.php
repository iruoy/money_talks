<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\ExchangeRate\FloatRates\FloatRatesClient;
use App\Message\SynchronizeExchangeRates;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;

final class SynchronizeExchangeRatesHandlerTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string TRANSPORT = 'scheduler_exchange_rates';
    private const string INDEX = '<a href="/daily/usd.json">USD</a><a href="/daily/eur.json">EUR</a>';
    private const string USD = '{"eur":{"code":"EUR","name":"Euro","rate":0.9,"inverseRate":1.11,"date":"Sat, 19 Dec 2026 10:00:00 GMT"}}';
    private const string EUR = '{"usd":{"code":"USD","name":"US Dollar","rate":1.11,"inverseRate":0.9,"date":"Sat, 19 Dec 2026 10:00:00 GMT"}}';

    private LockFactory $locks;
    private TestHandler $logs;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->locks = new LockFactory(new InMemoryStore());
        $this->logs = new TestHandler();
        $container = self::getContainer();
        $container->set('lock.default.factory', $this->locks);
        $container->get(LoggerInterface::class)->pushHandler($this->logs);
        $this->connection = $container->get(Connection::class);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testRegisteredWorkerHandlesScheduledMessageAndStoresRates(): void
    {
        $http = new MockHttpClient([new MockResponse(self::INDEX), new MockResponse(self::USD), new MockResponse(self::EUR)]);
        $events = new EventDispatcher();
        $handled = [];
        $events->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) use (&$handled): void {
            $handled[] = [$event->getReceiverName(), $event->getEnvelope()->getMessage()::class];
        });

        $this->runScheduledWorker($http, $events);

        $this->assertSame([[self::TRANSPORT, SynchronizeExchangeRates::class]], $handled);
        $this->assertSame(3, $http->getRequestsCount());
        $this->assertSame(['scheduled', 'successful', 1], $this->connection->fetchNumeric('SELECT trigger, status, imported FROM synchronization_run'));
        $this->assertSame(['1.11', '0.9', '2026-12-19 12:00:00'], $this->connection->fetchNumeric(<<<'SQL'
            SELECT first_to_second, second_to_first, retrieved_at AT TIME ZONE 'UTC'
            FROM exchange_rate JOIN currency_pair ON currency_pair_id = id
            WHERE first_currency_code = 'EUR' AND second_currency_code = 'USD'
              AND published_at = '2026-12-19 10:00:00+00'
            SQL));
        $probe = $this->locks->createLock('app:exchange-rates:update');
        $this->assertTrue($probe->acquire());
        $probe->release();
    }

    public function testWorkerReportsPartialFailureAfterNetworkRetry(): void
    {
        $http = new MockHttpClient([
            new MockResponse(self::INDEX),
            new MockResponse(self::USD),
            new MockResponse([new TransportException('Connection interrupted')]),
            new MockResponse([new TransportException('Connection interrupted again')]),
        ]);
        $events = new EventDispatcher();
        $failures = [];
        $events->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures): void {
            $failures[] = $event;
        });

        $this->runScheduledWorker($http, $events);

        $this->assertCount(1, $failures);
        $this->assertInstanceOf(SynchronizeExchangeRates::class, $failures[0]->getEnvelope()->getMessage());
        $this->assertInstanceOf(HandlerFailedException::class, $failures[0]->getThrowable());
        $this->assertStringContainsString('imported: 1, skipped: 0, failed: 1', $failures[0]->getThrowable()->getMessage());
        $this->assertSame(4, $http->getRequestsCount());
        $this->assertTrue($this->logs->hasErrorThatContains('Scheduled exchange rate synchronization failed'));
    }

    public function testContentionDoesNotFetchAndIsReported(): void
    {
        $lock = $this->locks->createLock('app:exchange-rates:update');
        $this->assertTrue($lock->acquire());
        $http = new MockHttpClient();
        try {
            $this->mockHttp($http);
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new SynchronizeExchangeRates());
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
            $this->mockHttp($http);
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new SynchronizeExchangeRates());
            self::fail('An exception must reach Messenger.');
        } catch (HandlerFailedException $exception) {
            $this->assertStringContainsString('Unexpected failure', $exception->getMessage());
            $this->assertTrue($this->logs->hasErrorThatContains('Scheduled exchange rate synchronization failed'));
            $this->assertTrue($probe->acquire());
            $probe->release();
        }
    }

    private function runScheduledWorker(MockHttpClient $http, EventDispatcher $events): void
    {
        $this->mockHttp($http);
        $clock = self::mockTime('2026-12-19 00:00:00 UTC');
        $container = self::getContainer();
        $receiver = $container->get('messenger.transport.'.self::TRANSPORT);
        $this->assertInstanceOf(SchedulerTransport::class, $receiver);

        $this->assertSame([], iterator_to_array($receiver->get(), false));
        $clock->sleep(12 * 60 * 60);
        new Worker([self::TRANSPORT => $receiver], $container->get('messenger.routable_message_bus'), $events)->run(['stop_when_empty' => true]);
    }

    private function mockHttp(MockHttpClient $http): void
    {
        self::getContainer()->set(FloatRatesClient::class, new FloatRatesClient($http, 'https://rates.example'));
    }
}
