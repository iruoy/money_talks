<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\ExchangeRate;
use App\Entity\User;
use App\Repository\ExchangeRateRepository;
use App\Twig\Components\Admin\ExchangeRates;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class AdminExchangeRatesTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;

    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private Connection $connection;
    private User $admin;

    protected function setUp(): void
    {
        self::mockTime('2026-12-19T13:00:00Z');
        $this->client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.75']);
        $this->client->disableReboot();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->manager->getConnection();
        $this->connection->beginTransaction();

        $this->admin = (new User())->setUsername('exchange-rates-admin')->setPassword('unused')->setRoles(['ROLE_ADMIN']);
        $this->manager->persist($this->admin);
        $this->manager->persist(new AllowedIp('192.0.2.75'));
        $this->manager->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testPageShowsExactLatestQuotesAndMissingData(): void
    {
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/exchange-rates');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-live-name-value="Admin:ExchangeRates"]', 'No currency pairs are stored');
        self::assertSelectorTextContains('[data-live-name-value="Admin:ExchangeRates"]', 'No currencies are stored');

        $this->addQuotes();
        $page = $this->client->request('GET', '/admin/exchange-rates');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Exchange rates');
        $pairs = $page->filter('table')->eq(0)->filter('tbody tr');
        $this->assertCount(2, $pairs);
        $this->assertStringContainsString('EUR / GBP No stored quotes Not available Not available', $pairs->first()->text());
        $quote = $pairs->last();
        $this->assertStringContainsString('1 EUR = 1.271234567890123456789 USD', $quote->text());
        $this->assertStringContainsString('1 USD = 0.78543210987654321000 EUR', $quote->text());
        $this->assertSame('2026-12-17 10:34:56 UTC', $quote->filter('time')->eq(0)->text());
        $this->assertSame('2026-12-18T14:00:00+00:00', $quote->filter('time')->eq(1)->attr('datetime'));
        $this->assertSame('2026-12-18 14:00:00 UTC', $quote->filter('time')->eq(1)->text());
        $this->assertStringContainsString('GBP British Pound', $page->filter('table')->eq(1)->text());
    }

    public function testPaginationAndCodeSearchAreIndependent(): void
    {
        $this->addQuotes();
        $eur = $this->manager->find(Currency::class, 'EUR');
        $this->assertInstanceOf(Currency::class, $eur);
        foreach (range('A', 'P') as $letter) {
            $currency = new Currency('AA'.$letter, 'Currency '.$letter);
            $this->manager->persist($currency);
            $this->manager->persist(new CurrencyPair($currency, $eur));
        }
        $this->manager->flush();

        $live = $this->liveRates();
        $page = $live->render()->crawler();
        $this->assertCount(ExchangeRates::PAGE_SIZE, $page->filter('table')->eq(0)->filter('tbody tr'));
        $this->assertCount(2, $page->filter('table.table-fixed.table-pin-rows'));
        $this->assertCount(1, $page->filter('[role="status"] [data-loading].absolute'));
        $this->assertSame('Next', $page->filter('nav[aria-label="Currency pair pages"] a[rel="next"]')->text());
        $this->assertSame('/admin/exchange-rates?pairPage=2', $page->filter('nav[aria-label="Currency pair pages"] a[rel="next"]')->attr('href'));
        $live->set('pairPage', 2);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('nav[aria-label="Currency pair pages"] [role="status"]', 'Page 2');
        self::assertSelectorTextSame('nav[aria-label="Currency pages"] [role="status"]', 'Page 1');
        self::assertSelectorNotExists('nav[aria-label="Currency pair pages"] a[rel="next"]');
        self::assertSelectorExists('nav[aria-label="Currency pair pages"] a[rel="prev"][href="/admin/exchange-rates"]');
        $this->assertCount(3, $live->render()->crawler()->filter('table')->eq(0)->filter('tbody tr'));

        $live->call('selectPair', ['firstCode' => 'EUR', 'secondCode' => 'USD']);
        self::assertSelectorExists('#exchange-rate-history-chart');
        $live->set('currencyPage', 2)->set('search', 'u');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#exchange-rate-history-chart');
        self::assertSelectorTextSame('nav[aria-label="Currency pages"] [role="status"]', 'Page 2');
        self::assertSelectorExists('nav[aria-label="Currency pages"] a[rel="prev"][href="/admin/exchange-rates?search=u"]');
        self::assertSelectorNotExists('nav[aria-label="Currency pair pages"]');
        self::assertSelectorTextSame('table:first-of-type tbody th', 'EUR / USD');
        self::assertSelectorNotExists('button[data-live-second-code-param="GBP"]');
        $live->set('search', ' usd / eur ');
        self::assertSelectorTextSame('table:first-of-type tbody th', 'EUR / USD');

        $live->set('search', 'USD/GBP');
        self::assertSelectorTextContains('section p[role="status"]', 'No currency pairs match this search.');
        $live->set('search', '%');
        self::assertSelectorTextContains('section p[role="status"]', 'No currency pairs match this search.');

        $this->client->request('GET', '/admin/exchange-rates?pairPage=2&currencyPage=2&search=EUR');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('nav[aria-label="Currency pair pages"] [role="status"]', 'Page 2');
        self::assertSelectorTextSame('nav[aria-label="Currency pages"] [role="status"]', 'Page 2');
        self::assertSelectorExists('#admin-rate-search[value="EUR"]');
        self::assertSelectorCount(3, '#pairs-2 tbody tr');
        self::assertSelectorCount(4, '#currencies-2 tbody tr');
    }

    public function testHistoryUsesTheStoredQuoteForTheSelectedDirection(): void
    {
        $this->addQuotes();
        $storedRates = $this->connection->fetchAllAssociative('SELECT * FROM exchange_rate ORDER BY currency_pair_id, published_at');
        $live = $this->liveRates();
        $live->call('selectPair', ['firstCode' => 'EUR', 'secondCode' => 'USD']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-live-name-value="Admin:ExchangeRateHistory"] canvas#exchange-rate-history-chart');
        self::assertSelectorTextSame('[data-live-name-value="Admin:ExchangeRateHistory"] [role="status"]', 'EUR to USD');
        self::assertSelectorExists('[data-live-action-param="switchDirection"]');
        $this->assertChartData('USD per 1 EUR', ['1.20', '1.271234567890123456789']);

        $live->call('selectPair', ['firstCode' => 'EUR', 'secondCode' => 'GBP']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-live-name-value="Admin:ExchangeRateHistory"]', 'No exchange rates were published');
        self::assertSelectorNotExists('#exchange-rate-history-chart');

        $history = $this->createLiveComponent('Admin:ExchangeRateHistory', ['sourceCode' => 'EUR', 'targetCode' => 'USD'], $this->client)
            ->actingAs($this->admin);
        $history->call('switchDirection');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-live-name-value="Admin:ExchangeRateHistory"] [role="status"]', 'USD to EUR');
        $this->assertChartData('EUR per 1 USD', ['0.82', '0.78543210987654321000']);

        $this->assertSame($storedRates, $this->connection->fetchAllAssociative('SELECT * FROM exchange_rate ORDER BY currency_pair_id, published_at'));
    }

    /** @param list<string> $rates */
    private function assertChartData(string $label, array $rates): void
    {
        $canvas = $this->client->getCrawler()->filter('#exchange-rate-history-chart');
        $payload = $canvas->attr('data-symfony--ux-chartjs--chart-view-value');
        $this->assertNotNull($payload);
        /** @var array{data: array{labels: list<string>, datasets: list<array{label: string, data: list<string>}>}} $chart */
        $chart = json_decode($payload, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(['2026-12-15', '2026-12-17'], $chart['data']['labels']);
        $this->assertSame($label, $chart['data']['datasets'][0]['label']);
        $this->assertSame($rates, $chart['data']['datasets'][0]['data']);
    }

    private function liveRates(): TestLiveComponent
    {
        return $this->createLiveComponent('Admin:ExchangeRates', client: $this->client)->actingAs($this->admin);
    }

    private function addQuotes(): void
    {
        $eur = new Currency('EUR', 'Euro');
        $gbp = new Currency('GBP', 'British Pound');
        $usd = new Currency('USD', 'US Dollar');
        $pair = new CurrencyPair($eur, $usd);
        foreach ([$eur, $gbp, $usd, $pair, new CurrencyPair($eur, $gbp)] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();

        $rates = self::getContainer()->get(ExchangeRateRepository::class);
        $rates->insert(new ExchangeRate(
            $pair,
            '1.271234567890123456789',
            '0.78543210987654321000',
            new \DateTimeImmutable('2026-12-17T12:34:56.123456+02:00'),
            new \DateTimeImmutable('2026-12-18T10:00:00-04:00'),
        ));
        $rates->insert(new ExchangeRate(
            $pair,
            '1.20',
            '0.82',
            new \DateTimeImmutable('2026-12-15T12:34:56Z'),
            new \DateTimeImmutable('2026-12-19T01:00:00Z'),
        ));
    }
}
