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
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\Translation\DataCollector\TranslationDataCollector;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class CurrencyConverterTest extends WebTestCase
{
    use ClockSensitiveTrait;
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
        self::assertSelectorExists('label[for="converter-amount"]');
        self::assertSelectorExists('label[for="converter-source"]');
        self::assertSelectorExists('label[for="converter-target"]');
        self::assertSelectorTextSame('#converter-target option[value=""][selected]', 'All currencies');
        self::assertSelectorExists('button[data-live-action-param="swapCurrencies"][disabled]');
        self::assertSelectorNotExists('#converter-result');
        self::assertSelectorExists('[role="status"] [data-loading="removeAttribute(hidden)"][hidden]');
        self::assertSelectorExists('[data-controller~="converter-request"][data-action~="live:connect->converter-request#attach"]');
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

    public function testEnglishCatalogueCoversResultsAndCurrencyPrecisionErrors(): void
    {
        $this->addRates();
        $this->client->loginUser($this->user);
        $this->client->enableProfiler();
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $this->assertNoMissingTranslations();

        $this->updateConverter('targetCurrency', 'USD');
        self::assertSelectorTextContains('#converter-result', '2.00 USD');
        $this->assertNoMissingTranslations();
        $this->assertConversionQueryCount(1);

        $this->updateConverter('amount', '1.001');
        self::assertSelectorTextSame('#converter-amount-error', 'The amount must have at most 2 fraction digits for EUR.');
        $this->assertNoMissingTranslations();
    }

    public function testReactiveConversionUsesOneCatalogueQueryAndOneRateQueryPerRequest(): void
    {
        $this->addRates();
        $this->client->loginUser($this->user);

        // The profiler's first request would also include the fixture writes.
        $this->client->request('GET', '/');
        $this->client->enableProfiler();
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('tbody tr:contains("USD") td:first-of-type', '2.00');
        $this->assertConversionQueryCount(1);

        $this->updateConverter('amount', '3.50');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[value="3.50"]');
        self::assertSelectorTextSame('tbody tr:contains("USD") td:first-of-type', '7.00');
        $this->assertConversionQueryCount(1);

        $this->updateConverter('sourceCurrency', 'USD');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('option[value="USD"][selected]');
        self::assertSelectorTextSame('tbody tr:contains("EUR") td:first-of-type', '1.75');
        $this->assertConversionQueryCount(1);

        $this->updateConverter('amount', '0');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#converter-amount[aria-invalid="true"]');
        $this->assertConversionQueryCount(0);
    }

    public function testResultsShowEveryQuotedCurrencyWithItsExactAmountAndPublicationTime(): void
    {
        $this->addRates();
        $live = $this->liveConverter();
        $table = $live->render()->crawler()->filter('.overflow-auto[role="region"][tabindex="0"] > table.table.table-zebra.table-pin-rows');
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

    public function testTargetSelectionAndSwapKeepTheAmountAndAllResults(): void
    {
        $this->addRates();
        $live = $this->liveConverter();
        $live->set('amount', '3.50');
        self::assertSelectorCount(4, '#converter-target option');
        self::assertSelectorNotExists('#converter-target option[value="EUR"], #converter-target option[value="AUD"]');

        $render = $live->set('targetCurrency', 'USD')->render();
        $this->assertSame(['sourceCode' => 'EUR', 'targetCode' => 'USD'], $live->getEmittedEvent($render, 'currencyPairSelected')['data'] ?? null);
        self::assertSelectorTextContains('#converter-result', '7.00 USD');
        self::assertSelectorTextContains('#converter-result', '1 EUR = 2 USD');
        self::assertSelectorCount(3, 'tbody tr');
        self::assertSelectorExists('button[data-live-action-param="swapCurrencies"]:not([disabled])');
        self::assertSelectorExists('button[data-live-target-code-param="USD"][aria-current="true"]');

        $render = $live->call('swapCurrencies')->render();
        $this->assertSame(['sourceCode' => 'USD', 'targetCode' => 'EUR'], $live->getEmittedEvent($render, 'currencyPairSelected')['data'] ?? null);
        self::assertSelectorExists('#converter-amount[value="3.50"]');
        self::assertSelectorExists('#converter-source option[value="USD"][selected]');
        self::assertSelectorExists('#converter-target option[value="EUR"][selected]');
        self::assertSelectorTextContains('#converter-result', '1.75 EUR');
        self::assertSelectorTextContains('#converter-result', '1 USD = 0.5 EUR');
        self::assertSelectorCount(1, 'tbody tr');

        $render = $live->set('amount', '5')->render();
        $this->assertSame([], $live->getEmittedEvents($render));
        self::assertSelectorTextContains('#converter-result', '2.50 EUR');
        $render = $live->set('targetCurrency', '')->render();
        $this->assertNotNull($live->getEmittedEvent($render, 'currencySourceChanged'));
        self::assertSelectorNotExists('#converter-result');
        self::assertSelectorExists('button[data-live-action-param="swapCurrencies"][disabled]');
        self::assertSelectorCount(1, 'tbody tr');
    }

    public function testChangingBothCurrenciesTogetherUsesTheSubmittedTarget(): void
    {
        $this->addRates();
        $live = $this->liveConverter();
        $render = $live->submitForm(['sourceCurrency' => 'USD', 'targetCurrency' => 'EUR'])->render();

        self::assertSelectorExists('#converter-target option[value="EUR"][selected]');
        self::assertSelectorTextContains('#converter-result', '0.50 EUR');
        $this->assertSame(['sourceCode' => 'USD', 'targetCode' => 'EUR'], $live->getEmittedEvent($render, 'currencyPairSelected')['data'] ?? null);
        $this->assertNull($live->getEmittedEvent($render, 'currencySourceChanged'));
    }

    public function testSwapPreservesPrecisionAndUsesTheStoredReverseQuote(): void
    {
        self::mockTime('2026-12-21T13:00:00Z');
        $this->addRates();
        $live = $this->liveConverter();
        $live->set('amount', '3.50')->set('targetCurrency', 'JPY');
        self::assertSelectorTextContains('#converter-result', 'Stale');
        $live->call('swapCurrencies');
        self::assertSelectorExists('#converter-amount[value="3.50"][aria-invalid="true"]');
        self::assertSelectorTextContains('#converter-amount-error', '0 fraction digits for JPY');
        self::assertSelectorNotExists('#converter-result');
        self::assertSelectorExists('#converter-target option[value="EUR"][selected]');
        $live->set('amount', '1000');
        self::assertSelectorTextContains('#converter-result', '6.66 EUR');
        self::assertSelectorTextContains('#converter-result', '1 JPY = 0.00666 EUR');
    }

    public function testUnavailableTargetsCannotBeSelectedOrSwapped(): void
    {
        $this->addRates();
        $live = $this->liveConverter();
        foreach (['AUD', 'EUR', 'QQQ', 'usd', ['USD']] as $target) {
            $render = $live->set('targetCurrency', $target)->render();
            $this->assertNull($live->getEmittedEvent($render, 'currencyPairSelected'));
            self::assertSelectorNotExists('#converter-result');
            self::assertSelectorExists('#converter-target option[value=""][selected]');
        }
        $live->call('swapCurrencies');
        self::assertSelectorExists('#converter-source option[value="EUR"][selected]');
        self::assertSelectorCount(3, 'tbody tr');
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
        self::assertSelectorTextContains('button.btn-primary[data-live-target-code-param="USD"][aria-current="true"]', 'Selected for history');
        self::assertSelectorExists('button[data-live-target-code-param="USD"][aria-label="Selected for history: EUR to USD"]');
        self::assertSelectorExists('#converter-target option[value="USD"][selected]');
        self::assertSelectorTextContains('#converter-result', '2.00 USD');

        $render = $live->set('amount', '3')->render();
        $this->assertNull($live->getEmittedEvent($render, 'currencySourceChanged'));
        self::assertSelectorExists('button[data-live-target-code-param="USD"][aria-current="true"]');

        $render = $live->set('sourceCurrency', 'USD')->render();
        $this->assertNotNull($live->getEmittedEvent($render, 'currencySourceChanged'));
        self::assertSelectorNotExists('button[aria-current="true"]');
        self::assertSelectorNotExists('#converter-result');
        self::assertSelectorExists('#converter-target option[value=""][selected]');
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
            self::assertSelectorExists('#converter-amount[aria-invalid="true"][aria-describedby="converter-amount-error"]');
            self::assertSelectorTextContains('#converter-amount-error[aria-live="polite"]', 'The amount must');
            self::assertSelectorNotExists('#converter-no-rates');
        }

        $live->set('amount', '2');
        foreach (['GBP', 'QQQ', 'eur'] as $currency) {
            $component = $this->component($live->set('sourceCurrency', $currency));
            self::assertResponseIsSuccessful();
            $this->assertSame([], $component->getResults());
            $this->assertArrayHasKey('sourceCurrency', $component->getValidationErrors());
            self::assertSelectorExists('#converter-source[aria-invalid="true"][aria-describedby="converter-source-error"]');
            self::assertSelectorTextContains('#converter-source-error[aria-live="polite"]', 'Select a supported source currency.');
        }

        $component = $this->component($live->set('sourceCurrency', 'EUR'));
        $this->assertSame([], $component->getValidationErrors());
        $this->assertSame('USD 4.00', (string) $component->getResults()['USD']->amount);
        self::assertSelectorNotExists('[aria-invalid="true"]');
        self::assertSelectorTextSame('#converter-amount-error', '');
        self::assertSelectorTextSame('#converter-source-error', '');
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
        self::assertSelectorTextContains('#converter-no-rates', 'No exchange rates are available for USD.');
        self::assertSelectorNotExists('table');
    }

    public function testAnEmptyCatalogueDoesNotRequireAConversion(): void
    {
        $component = $this->component($this->liveConverter());
        self::assertResponseIsSuccessful();
        $this->assertSame('', $component->sourceCurrency);
        $this->assertSame([], $component->getSourceCurrencies());
        $this->assertSame([], $component->getResults());
        $this->assertSame([], $component->getValidationErrors());
        self::assertSelectorTextContains('#converter-no-currencies', 'No currencies are available yet.');
        self::assertSelectorExists('#converter-source[disabled]');
        self::assertSelectorExists('#converter-target[disabled]');
    }

    public function testFridayRatesStayCurrentOnSundayEvening(): void
    {
        self::mockTime('2026-12-20T23:28:13Z');
        $this->addRates();

        $this->liveConverter()->set('targetCurrency', 'USD');
        self::assertSelectorTextContains('#converter-result', '2.00 USD');
        self::assertSelectorNotExists('#converter-result:contains("Stale"), tbody tr:contains("Stale")');
    }

    public function testMissingAndStaleRatesAreIdentifiedWithoutHidingOtherResults(): void
    {
        self::mockTime('2026-12-21T13:00:00Z');
        $this->addRates();
        $live = $this->liveConverter();
        $crawler = $live->render()->crawler();
        $this->assertSame('Some exchange rates are unavailable.', $crawler->filter('#converter-missing-rates summary')->text());
        $this->assertSame('AUD', $crawler->filter('#converter-missing-rates p')->text());
        $this->assertCount(1, $crawler->filter('tbody tr:contains("Stale")'));
        $this->assertStringContainsString('JPY', $crawler->filter('tbody tr:contains("Stale")')->text());
        $this->assertCount(1, $crawler->filter('tbody tr:contains("JPY") button:not([disabled])'));
        $this->assertCount(1, $crawler->filter('tbody tr:contains("USD") button:not([disabled])'));

        $live->set('sourceCurrency', 'AUD');
        self::assertSelectorTextContains('#converter-no-rates', 'No exchange rates are available for AUD.');
        self::assertSelectorNotExists('#converter-missing-rates');
        self::assertSelectorNotExists('table');

        $live->set('sourceCurrency', 'EUR');
        self::assertSelectorNotExists('#converter-no-rates');
        self::assertSelectorTextSame('tbody tr:contains("USD") td:first-of-type', '2.00');
    }

    public function testRateReadFailureShowsARetryInsteadOfMisreportingMissingRates(): void
    {
        $this->addRates();
        $live = $this->liveConverter();
        $live->render();
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement('ALTER TABLE exchange_rate RENAME TO unavailable_exchange_rate');
            $live->set('amount', '3');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('#converter-data-error', 'Exchange rate data could not be loaded.');
            self::assertSelectorExists('button[type="button"][data-action="live#$render"]:not([disabled])');
            self::assertSelectorNotExists('#converter-no-rates');
            self::assertSelectorNotExists('table');
            self::assertSelectorExists('#converter-amount[value="3"]:not([aria-invalid])');
        } finally {
            $this->connection->rollBack();
        }

        $live->refresh();
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#converter-data-error');
        self::assertSelectorExists('#converter-amount[value="3"]');
        self::assertSelectorTextSame('tbody tr:contains("USD") td:first-of-type', '6.00');
    }

    public function testCatalogueReadFailureOffersAFullReload(): void
    {
        $this->addRates();
        $this->client->loginUser($this->user);

        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement('ALTER TABLE currency RENAME TO unavailable_currency');
            $page = $this->client->request('GET', '/');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('#converter-data-error', 'Exchange rate data could not be loaded.');
            $reloadLink = '[data-live-name-value="CurrencyConverter"] > a[href="/"][data-turbo="false"]';
            self::assertSelectorTextSame($reloadLink, 'Reload converter');
            self::assertSelectorExists('#converter-source[disabled]');
            self::assertSelectorNotExists('#converter-no-currencies, button[data-action="live#$render"]');
        } finally {
            $this->connection->rollBack();
        }

        $this->client->click($page->filter($reloadLink)->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#converter-data-error');
        self::assertSelectorExists('option[value="EUR"][selected]');
        self::assertSelectorTextSame('tbody tr:contains("USD") td:first-of-type', '2.00');
    }

    private function updateConverter(string $model, string $value): void
    {
        $root = $this->client->getCrawler()->filter('[data-live-name-value="CurrencyConverter"]');
        $endpoint = $root->attr('data-live-url-value');
        $this->assertNotNull($endpoint);
        $props = $root->attr('data-live-props-value');
        $this->assertNotNull($props);

        $this->client->enableProfiler();
        $this->client->request('POST', $endpoint, [
            'data' => json_encode(['props' => json_decode($props, true, flags: \JSON_THROW_ON_ERROR), 'updated' => [$model => $value]], \JSON_THROW_ON_ERROR),
        ], server: [
            'HTTP_ACCEPT' => 'application/vnd.live-component+html',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_X_LIVE_URL' => '/',
        ]);
    }

    private function assertNoMissingTranslations(): void
    {
        $profile = $this->client->getProfile();
        $this->assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('translation');
        $this->assertInstanceOf(TranslationDataCollector::class, $collector);
        $this->assertSame(0, $collector->getCountMissings());
    }

    private function assertConversionQueryCount(int $rateQueries): void
    {
        $profile = $this->client->getProfile();
        $this->assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        $this->assertInstanceOf(DoctrineDataCollector::class, $collector);

        $catalogueCount = $rateCount = 0;
        foreach ($collector->getGroupedQueries() as $queries) {
            foreach ($queries as $query) {
                if (1 === preg_match('/\b(?:FROM|JOIN)\s+"?currency"?\b/i', $query['sql'])) {
                    $catalogueCount += $query['count'];
                }
                if (1 === preg_match('/\b(?:FROM|JOIN)\s+"?(?:currency_pair|exchange_rate)"?\b/i', $query['sql'])) {
                    $rateCount += $query['count'];
                }
            }
        }

        $this->assertSame(1, $catalogueCount);
        $this->assertSame($rateQueries, $rateCount);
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
