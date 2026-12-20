<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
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

    public function testAdministrationNavigationRequiresAnAdmin(): void
    {
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/login');

        $this->client->loginUser($this->member);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('header a[href="/admin"]');
        $this->client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('GET', '/_components/Admin%3ADashboard');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('header a[href="/admin"]', 'Administration');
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
