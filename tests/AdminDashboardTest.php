<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\SynchronizationRun;
use App\Entity\User;
use App\ExchangeRate\FloatRates\FloatRatesClient;
use App\ExchangeRate\LockedExchangeRateSynchronizer;
use App\ExchangeRate\PortalSynchronizationQueue;
use App\ExchangeRate\SyncFailure;
use App\ExchangeRate\SyncResult;
use App\ExchangeRate\SyncTrigger;
use App\Message\SynchronizeExchangeRates;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class AdminDashboardTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private KernelBrowser $client;
    private Connection $connection;
    private EntityManagerInterface $manager;
    private User $admin;
    private User $member;

    protected function setUp(): void
    {
        $this->client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.87']);
        $this->client->disableReboot();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->manager->getConnection();
        $this->connection->beginTransaction();

        $this->admin = (new User())->setUsername('dashboard-admin')->setPassword('unused')->setRoles(['ROLE_ADMIN']);
        $this->member = (new User())->setUsername('dashboard-member')->setPassword('unused');
        $this->manager->persist($this->admin);
        $this->manager->persist($this->member);
        $this->manager->persist(new AllowedIp('192.0.2.87'));
        $this->manager->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    #[TestWith(['/admin/users?page=0'])]
    #[TestWith(['/admin/synchronizations?page=bad'])]
    public function testInvalidAdminPageDefaultsToPageOne(string $url): void
    {
        $this->client->loginUser($this->admin);
        $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-live-props-value*=\'"page":1\']');
    }

    public function testAdministrationNavigationRequiresAnAdmin(): void
    {
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('header a[href="/admin"]');

        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('header a[href="/admin"]', 'Administration');
    }

    public function testPortalQueuesOnceAndRefreshesWhenTheWorkerFinishes(): void
    {
        $http = new MockHttpClient([
            function (): MockResponse {
                $this->assertSame('running', $this->connection->fetchOne('SELECT status FROM synchronization_run'));

                return new MockResponse('<a href="/daily/usd.json">USD</a>');
            },
            new MockResponse('{"eur":{"code":"EUR","name":"Euro","rate":0.9,"inverseRate":1.11,"date":"Sat, 19 Dec 2026 10:00:00 GMT"}}'),
        ]);
        self::getContainer()->set(FloatRatesClient::class, new FloatRatesClient($http, 'https://rates.example'));
        $live = $this->createLiveComponent('Admin:Dashboard', client: $this->client)->actingAs($this->admin);
        $this->assertCount(0, $live->render()->crawler()->filter('[data-poll]'));
        $page = $live->call('synchronize')->render()->crawler();
        $this->assertStringContainsString('Synchronization queued.', $page->text());
        $this->assertCount(1, $page->filter('[data-poll] button[data-live-action-param="synchronize"][disabled]'));
        $live->call('synchronize');
        self::assertQueuedMessageCount(1, 'async', SynchronizeExchangeRates::class);
        $this->assertSame(0, $http->getRequestsCount());

        $message = self::getQueuedMessages('async')[0]->getMessage();
        $this->assertSame(1, self::consumeQueuedMessages('async'));
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
        $this->assertSame(2, $http->getRequestsCount());
        $this->assertSame([['portal', 'successful', 1]], $this->connection->fetchAllNumeric('SELECT trigger, status, imported FROM synchronization_run'));
        $page = $live->refresh()->render()->crawler();
        $this->assertCount(0, $page->filter('[data-poll]'));
        $this->assertStringContainsString('Synchronization completed.', $page->text());
        $this->assertCount(2, $page->filter('time'));
        $this->assertSame('1', $page->filter('dd .stat-value')->last()->text());
    }

    public function testDispatchFailureRollsBackThePendingRun(): void
    {
        self::getContainer()->get('event_dispatcher')->addListener(SendMessageToTransportsEvent::class, static function (): never {
            throw new \RuntimeException('Transport unavailable');
        });
        $live = $this->createLiveComponent('Admin:Dashboard', client: $this->client)->actingAs($this->admin);
        $page = $live->call('synchronize')->render()->crawler();
        $this->assertStringContainsString('Synchronization could not be queued.', $page->text());
        $this->assertCount(0, $page->filter('[data-poll]'));
        self::assertQueuedMessageCount(0, 'async');
        $this->assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM synchronization_run'));
    }

    public function testDashboardPollsDuringAScheduledRunInsteadOfQueuingAnother(): void
    {
        $lock = self::getContainer()->get(LockFactory::class)->createLock(LockedExchangeRateSynchronizer::LOCK_RESOURCE);
        $this->assertTrue($lock->acquire());
        $run = new SynchronizationRun(SyncTrigger::Scheduled, new \DateTimeImmutable());
        $this->manager->persist($run);
        $this->manager->flush();
        $live = $this->createLiveComponent('Admin:Dashboard', client: $this->client)->actingAs($this->admin);
        $page = $live->render()->crawler();
        $this->assertStringContainsString('Synchronization running.', $page->text());
        $this->assertCount(1, $page->filter('[data-poll] button[data-live-action-param="synchronize"][disabled]'));
        $live->call('synchronize');
        self::assertQueuedMessageCount(0, 'async');
        $this->assertSame('running', $this->connection->fetchOne('SELECT status FROM synchronization_run'));

        // Simulate process exit without a final status update.
        $lock->release();
        $page = $live->refresh()->render()->crawler();
        $this->assertCount(0, $page->filter('[data-poll]'));
        $this->assertStringContainsString(SyncFailure::Unexpected->value, $page->text());
        $this->assertCount(1, $page->filter('button[data-live-action-param="synchronize"]:not([disabled])'));
        $live->call('synchronize');
        self::assertQueuedMessageCount(1, 'async');
    }

    public function testEnqueueRecoversInterruptedAttemptsWithoutADashboardVisit(): void
    {
        $start = new \DateTimeImmutable('-1 hour');
        foreach (SyncTrigger::cases() as $trigger) {
            $this->manager->persist(new SynchronizationRun($trigger, $start));
        }
        $this->manager->flush();

        $queue = self::getContainer()->get(PortalSynchronizationQueue::class);
        $this->assertTrue($queue->enqueue());
        $this->assertFalse($queue->enqueue());
        self::assertQueuedMessageCount(1, 'async');
        $this->assertSame(['cli', 'portal', 'scheduled'], $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT trigger FROM synchronization_run
            WHERE status = 'failed' AND finished_at IS NOT NULL AND failure_summary = ?
            ORDER BY trigger
            SQL, [SyncFailure::Unexpected->value]));
        $this->assertSame(1, $this->connection->fetchOne("SELECT COUNT(*) FROM synchronization_run WHERE status = 'queued' AND finished_at IS NULL"));
    }

    public function testRedeliveryNeverRepeatsAnInterruptedPortalImport(): void
    {
        $http = new MockHttpClient();
        self::getContainer()->set(FloatRatesClient::class, new FloatRatesClient($http, 'https://rates.example'));
        $run = new SynchronizationRun(SyncTrigger::Portal, new \DateTimeImmutable());
        $this->manager->persist($run);
        $this->manager->flush();
        $message = new SynchronizeExchangeRates($run->id);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $lock = self::getContainer()->get(LockFactory::class)->createLock(LockedExchangeRateSynchronizer::LOCK_RESOURCE);
        $this->assertTrue($lock->acquire());
        $bus->dispatch($message);
        $this->assertSame('running', $this->connection->fetchOne('SELECT status FROM synchronization_run'));
        $lock->release();
        $bus->dispatch($message);
        $bus->dispatch($message);
        $this->assertSame(0, $http->getRequestsCount());
        $this->assertSame([['failed', SyncFailure::Unexpected->value]], $this->connection->fetchAllNumeric('SELECT status, failure_summary FROM synchronization_run'));
    }

    public function testContentionBeforeAndAfterQueueingDoesNotStartImports(): void
    {
        $http = new MockHttpClient();
        self::getContainer()->set(FloatRatesClient::class, new FloatRatesClient($http, 'https://rates.example'));
        $lock = self::getContainer()->get(LockFactory::class)->createLock('app:exchange-rates:update');
        $this->assertTrue($lock->acquire());
        $live = $this->createLiveComponent('Admin:Dashboard', client: $this->client)->actingAs($this->admin);
        $page = $live->call('synchronize')->render()->crawler();
        $this->assertStringContainsString('already queued or running', $page->text());
        self::assertQueuedMessageCount(0, 'async');
        $lock->release();
        $live->call('synchronize');
        $this->assertTrue($lock->acquire());
        try {
            self::consumeQueuedMessages('async');
            self::fail('Expected contention to reach Messenger.');
        } catch (HandlerFailedException) {
            $this->assertSame(0, $http->getRequestsCount());
        } finally {
            $lock->release();
        }
        $page = $live->refresh()->render()->crawler();
        $this->assertCount(0, $page->filter('[data-poll]'));
        $this->assertStringContainsString(SyncFailure::Busy->value, $page->text());
    }

    public function testWorkerFailureStopsPollingAndDoesNotRetryTheImport(): void
    {
        $calls = 0;
        $http = new MockHttpClient(static function () use (&$calls): never {
            ++$calls;
            throw new \RuntimeException('Unexpected failure');
        });
        self::getContainer()->set(FloatRatesClient::class, new FloatRatesClient($http, 'https://rates.example'));
        $live = $this->createLiveComponent('Admin:Dashboard', client: $this->client)->actingAs($this->admin);
        $live->call('synchronize');
        try {
            self::consumeQueuedMessages('async');
            self::fail('Expected failure to reach Messenger.');
        } catch (HandlerFailedException $exception) {
            $this->assertInstanceOf(UnrecoverableExceptionInterface::class, $exception->getPrevious());
            $this->assertSame(1, $calls);
        }
        $page = $live->refresh()->render()->crawler();
        $this->assertCount(0, $page->filter('[data-poll]'));
        $this->assertStringContainsString(SyncFailure::Unexpected->value, $page->text());
        $this->assertCount(1, $page->filter('button[data-live-action-param="synchronize"]:not([disabled])'));
    }

    public function testAdminPagesShareNavigationAndMarkTheCurrentPage(): void
    {
        $this->client->loginUser($this->admin);
        foreach ([
            '/admin' => 'Dashboard',
            '/admin/users' => 'Users',
            '/admin/allowed-ips' => 'Allowed IP entries',
            '/admin/exchange-rates' => 'Exchange rates',
            '/admin/synchronizations' => 'Synchronizations',
        ] as $path => $heading) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('h1', $heading);
            self::assertSelectorCount(5, 'nav[aria-label="Administration"] a');
            self::assertSelectorCount(1, 'nav[aria-label="Administration"] a[aria-current="page"]');
            self::assertSelectorExists(\sprintf('nav a[aria-current="page"][href="%s"]', $path));
            self::assertSelectorTextSame('header a[href="/"]', 'Back to converter');
        }
    }

    public function testLiveDashboardRefreshesCountsAndShowsUnavailableSchedule(): void
    {
        $live = $this->createLiveComponent('Admin:Dashboard', client: $this->client)->actingAs($this->admin);
        $page = $live->render()->crawler();
        self::assertResponseIsSuccessful();
        $this->assertSame('None recorded', $page->filter('dd .block')->first()->text());
        $this->assertStringContainsString('Every 12 hours', $page->text());
        $this->assertStringContainsString('Not available. The worker sets the schedule when it starts.', $page->text());
        $this->assertCount(0, $page->filter('time'));
        $this->assertCount(1, $page->filter('[role="status"] [data-loading="show"]'));

        $eur = new Currency('EUR', 'Euro');
        $usd = new Currency('USD', 'US Dollar');
        foreach ([$eur, $usd, new CurrencyPair($eur, $usd), new AllowedIp('198.51.100.0/24')] as $entry) {
            $this->manager->persist($entry);
        }
        $this->manager->flush();

        $page = $live->refresh()->render()->crawler();
        self::assertResponseIsSuccessful();
        $this->assertSame(
            ['2', '2', '2', '1'],
            $page->filter('dd .stat-value')->each(static fn (Crawler $stat): string => $stat->text()),
        );
        $this->assertCount(0, $page->filter('dd .block'));
    }

    public function testSynchronizationHistoryAndDashboardRetainTheLastSuccess(): void
    {
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/synchronizations');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'No synchronization attempts yet.');

        $history = $this->createLiveComponent('Admin:Synchronizations', client: $this->client)->actingAs($this->admin);
        $history->render();

        $start = new \DateTimeImmutable('2026-12-19 10:00:00 UTC');
        $first = new SynchronizationRun(SyncTrigger::Cli, $start);
        $first->finish(new SyncResult(10, 5, 0), $start->modify('+3 seconds'));
        $this->manager->persist($first);
        for ($i = 1; $i <= 20; ++$i) {
            $run = new SynchronizationRun(SyncTrigger::Scheduled, $start->modify("+$i minutes"));
            $run->finish(new SyncResult(0, 0, 1, 1, SyncFailure::Feed), $run->startedAt->modify('+1 second'));
            $this->manager->persist($run);
        }
        $this->manager->flush();
        $this->manager->clear();

        $page = $history->refresh()->render()->crawler();
        $this->assertCount(20, $page->filter('tbody tr'));
        $this->assertStringContainsString('10:20:00 Scheduled Failed 1 s 0 0 1', $page->filter('tbody tr')->first()->text());
        $this->assertCount(1, $page->filter('a[rel="next"][data-live-action-param="goToPage"][data-live-page-param="2"]'));
        $page = $history->call('goToPage', ['page' => 2])->render()->crawler();
        $this->assertCount(1, $page->filter('tbody tr'));
        $this->assertStringContainsString('CLI Successful 3 s 10 5 0', $page->filter('tbody tr')->text());

        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Latest attempt 2026-12-19 10:20:00 UTC (Failed)');
        self::assertSelectorTextContains('main', 'Last successful synchronization 2026-12-19 10:00:03 UTC');
    }

    public function testDatabaseFailureShowsAnErrorAndAllowsRetry(): void
    {
        $live = $this->createLiveComponent('Admin:Dashboard', client: $this->client)->actingAs($this->admin);
        $live->render();
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement('ALTER TABLE currency_pair RENAME TO unavailable_currency_pair');
            $live->refresh();
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('[role="alert"]', 'Dashboard counts could not be loaded.');
            self::assertSelectorTextSame('button[data-action="live#$render"]', 'Try again');
            self::assertSelectorNotExists('dd .stat-value');
        } finally {
            $this->connection->rollBack();
        }

        $live->refresh();
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[role="alert"]');
        self::assertSelectorTextSame('button[data-action="live#$render"]', 'Refresh counts');
    }
}
