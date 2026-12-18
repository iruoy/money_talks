<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\ExchangeRate;
use App\Entity\User;
use App\Repository\ExchangeRateRepository;
use App\Twig\Components\CurrencyConverter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class CurrencyConverterTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.37']);
        $this->client->disableReboot();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->manager->getConnection();
        $this->connection->beginTransaction();
        $this->manager->persist(new AllowedIp('192.0.2.37'));
        $this->user = (new User())->setUsername('converter-user')->setPassword('unused');
        $this->manager->persist($this->user);
        $this->manager->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheHomePageAndLiveRequestsRequireAuthentication(): void
    {
        $this->addRates();

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[data-model="debounce(300)|amount"][value="1"][inputmode="decimal"]');
        self::assertSelectorExists('select[data-model="on(change)|sourceCurrency"] option[value="EUR"][selected]');
        self::assertSelectorNotExists('option[value="QQQ"]');

        $root = $page->filter('[data-live-name-value="CurrencyConverter"]');
        $endpoint = $root->attr('data-live-url-value');
        $this->assertNotNull($endpoint);
        $props = $root->attr('data-live-props-value');
        $this->assertNotNull($props);
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', $endpoint, [
            'data' => json_encode(['props' => json_decode($props, true, flags: \JSON_THROW_ON_ERROR), 'updated' => ['amount' => '3']], \JSON_THROW_ON_ERROR),
        ], server: ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertResponseHeaderSame('X-Live-Redirect', '1');
        self::assertResponseHeaderSame('Location', 'http://localhost/login');
    }

    public function testConversionUpdatesWithTheAmountAndSourceCurrency(): void
    {
        $this->addRates();
        $live = $this->liveConverter();

        $component = $this->component($live);
        $this->assertSame('EUR', $component->sourceCurrency);
        $this->assertSame('USD 2.00', (string) $component->getResults()['USD']->amount);

        $live->set('amount', '3.50');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[value="3.50"]');
        $results = $this->component($live)->getResults();
        $this->assertSame('USD 7.00', (string) $results['USD']->amount);
        $this->assertSame('EUR', $results['USD']->quote->sourceCode);

        $live->set('sourceCurrency', 'USD');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('option[value="USD"][selected]');
        $this->assertSame('EUR 1.75', (string) $this->component($live)->getResults()['EUR']->amount);
    }

    public function testResultsShowEveryQuotedCurrencyWithItsExactAmountAndPublicationTime(): void
    {
        $this->addRates();
        $live = $this->liveConverter();
        $table = $live->render()->crawler()->filter('.overflow-x-auto[role="region"][tabindex="0"] > table.table.table-zebra');
        $this->assertSame('Conversion results', $table->filter('caption')->text());
        $this->assertCount(3, $table->filter('tbody tr'));

        foreach ([
            ['JPY (Japanese Yen)', '150', '1 EUR = 150.123456789012345678 JPY', '2026-12-17T12:34:56+00:00'],
            ['KWD (Kuwaiti Dinar)', '0.125', '1 EUR = 0.125 KWD', '2026-12-18T02:00:00+00:00'],
            ['USD (US Dollar)', '2.00', '1 EUR = 2 USD', '2026-12-18T00:00:00+00:00'],
        ] as $index => [$currency, $amount, $rate, $publishedAt]) {
            $row = $table->filter('tbody tr')->eq($index);
            $this->assertSame($currency, $row->filter('th[scope="row"]')->text());
            $this->assertSame($amount, $row->filter('td')->eq(0)->text());
            $this->assertSame($rate, $row->filter('td')->eq(1)->text());
            $this->assertSame($publishedAt, $row->filter('time')->attr('datetime'));
        }

        $this->assertSame('2026-12-17 12:34:56 UTC', $table->filter('time')->first()->text());

        $live->set('amount', '9007199254740993');
        $this->assertSame('18014398509481986.00', $live->render()->crawler()->filter('tbody tr')->last()->filter('td')->eq(0)->text());

        $live->set('amount', '3.50')->set('sourceCurrency', 'USD');
        $rows = $live->render()->crawler()->filter('tbody tr');
        $this->assertCount(1, $rows);
        $this->assertSame('1.75', $rows->filter('td')->eq(0)->text());
        $this->assertSame('1 USD = 0.5 EUR', $rows->filter('td')->eq(1)->text());
    }

    public function testSelectingAResultEmitsItsDirectedPairAndMarksItAsCurrent(): void
    {
        $this->addRates();
        $live = $this->liveConverter();

        $this->assertCount(1, $live->render()->crawler()->filter(
            'button[type="button"][data-action="live#action"][data-live-action-param="selectPair"]'
            .'[data-live-source-code-param="EUR"][data-live-target-code-param="USD"]:not([tabindex]):not([disabled])',
        ));

        $render = $live->call('selectPair', ['sourceCode' => 'EUR', 'targetCode' => 'USD'])->render();
        self::assertResponseIsSuccessful();
        $this->assertSame(['sourceCode' => 'EUR', 'targetCode' => 'USD'], $live->getEmittedEvent($render, 'currencyPairSelected')['data'] ?? null);
        self::assertSelectorExists('button[data-live-target-code-param="USD"][aria-current="true"]');

        $live->set('amount', '3');
        self::assertSelectorExists('button[data-live-target-code-param="USD"][aria-current="true"]');

        $live->set('sourceCurrency', 'USD');
        self::assertSelectorNotExists('button[aria-current="true"]');
        $render = $live->call('selectPair', ['sourceCode' => 'USD', 'targetCode' => 'EUR'])->render();
        $this->assertSame(['sourceCode' => 'USD', 'targetCode' => 'EUR'], $live->getEmittedEvent($render, 'currencyPairSelected')['data'] ?? null);
    }

    public function testPairSelectionRejectsUnquotedOrInvalidPairs(): void
    {
        $this->addRates();
        $live = $this->liveConverter();

        foreach ([
            ['sourceCode' => 'USD', 'targetCode' => 'JPY'],
            ['sourceCode' => 'EUR', 'targetCode' => 'AUD'],
            ['sourceCode' => 'EUR', 'targetCode' => 'EUR'],
            ['sourceCode' => 'EUR', 'targetCode' => 'usd'],
            ['sourceCode' => 'EUR', 'targetCode' => ['USD']],
            ['sourceCode' => 'EUR'],
        ] as $arguments) {
            $render = $live->call('selectPair', $arguments)->render();
            self::assertResponseIsSuccessful();
            $this->assertSame([], $live->getEmittedEvents($render));
            self::assertSelectorNotExists('button[aria-current="true"]');
        }

        $render = $live->set('amount', '0')->call('selectPair', ['sourceCode' => 'EUR', 'targetCode' => 'USD'])->render();
        self::assertResponseIsSuccessful();
        $this->assertSame([], $live->getEmittedEvents($render));
    }

    public function testWritableInputIsValidatedAndValidInputRestoresResults(): void
    {
        $this->addRates();
        $live = $this->liveConverter();

        foreach (['0', '-1', '1e2', '1.001', 2, ['2']] as $amount) {
            $component = $this->component($live->set('amount', $amount));
            self::assertResponseIsSuccessful();
            $this->assertSame([], $component->getResults());
            $this->assertArrayHasKey('amount', $component->getValidationErrors());
        }

        $live->set('amount', '2');
        foreach (['GBP', 'QQQ', 'eur'] as $currency) {
            $component = $this->component($live->set('sourceCurrency', $currency));
            self::assertResponseIsSuccessful();
            $this->assertSame([], $component->getResults());
            $this->assertArrayHasKey('sourceCurrency', $component->getValidationErrors());
        }

        $component = $this->component($live->set('sourceCurrency', 'EUR'));
        $this->assertSame([], $component->getValidationErrors());
        $this->assertSame('USD 4.00', (string) $component->getResults()['USD']->amount);
    }

    public function testMissingEurFallsBackToAnAvailableCurrencyAndMissingRatesGiveNoResults(): void
    {
        $this->manager->persist(new Currency('USD', 'US Dollar'));
        $this->manager->flush();

        $component = $this->component($this->liveConverter());
        self::assertResponseIsSuccessful();
        $this->assertSame('USD', $component->sourceCurrency);
        $this->assertSame([], $component->getResults());
        $this->assertSame([], $component->getValidationErrors());
    }

    public function testAnEmptyCatalogueDoesNotRequireAConversion(): void
    {
        $component = $this->component($this->liveConverter());
        self::assertResponseIsSuccessful();
        $this->assertSame('', $component->sourceCurrency);
        $this->assertSame([], $component->getSourceCurrencies());
        $this->assertSame([], $component->getResults());
        $this->assertSame([], $component->getValidationErrors());
    }

    private function addRates(): void
    {
        $eur = new Currency('EUR', 'Euro');
        $jpy = new Currency('JPY', 'Japanese Yen');
        $kwd = new Currency('KWD', 'Kuwaiti Dinar');
        $usd = new Currency('USD', 'US Dollar');
        $usdPair = new CurrencyPair($eur, $usd);
        $jpyPair = new CurrencyPair($eur, $jpy);
        $kwdPair = new CurrencyPair($eur, $kwd);
        foreach ([new Currency('AUD', 'Australian Dollar'), $eur, $jpy, $kwd, $usd, new Currency('QQQ', 'Unsupported'), $usdPair, $jpyPair, $kwdPair] as $entity) {
            $this->manager->persist($entity);
        }

        $this->manager->flush();
        $rates = self::getContainer()->get(ExchangeRateRepository::class);
        foreach ([
            [$usdPair, '2', '0.5', '2026-12-18T00:00:00Z'],
            [$jpyPair, '150.123456789012345678', '0.00666', '2026-12-17T12:34:56Z'],
            [$kwdPair, '0.125', '8', '2026-12-18T02:00:00Z'],
        ] as [$pair, $direct, $inverse, $publishedAt]) {
            $rates->insert(new ExchangeRate(
                $pair,
                $direct,
                $inverse,
                new \DateTimeImmutable($publishedAt),
                new \DateTimeImmutable('2026-12-18T03:00:00Z'),
            ));
        }
    }

    private function liveConverter(): TestLiveComponent
    {
        return $this->createLiveComponent('CurrencyConverter', client: $this->client)->actingAs($this->user);
    }

    private function component(TestLiveComponent $live): CurrencyConverter
    {
        $component = $live->component();
        $this->assertInstanceOf(CurrencyConverter::class, $component);

        return $component;
    }
}
