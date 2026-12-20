<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\ExchangeRate;
use App\Entity\User;
use App\Repository\ExchangeRateRepository;
use App\Twig\Components\ExchangeRateHistory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class ExchangeRateHistoryComponentTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;

    private KernelBrowser $client;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        self::mockTime('2026-12-19T13:00:00Z');
        $this->client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.37']);
        $this->client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $this->connection->beginTransaction();

        $this->user = (new User())->setUsername('history-user')->setPassword('unused');
        $eur = new Currency('EUR', 'Euro');
        $gbp = new Currency('GBP', 'British Pound');
        $usd = new Currency('USD', 'US Dollar');
        $pair = new CurrencyPair($eur, $usd);
        $gbpPair = new CurrencyPair($eur, $gbp);
        foreach ([$this->user, new AllowedIp('192.0.2.37'), $eur, $gbp, $usd, $pair, $gbpPair] as $entity) {
            $manager->persist($entity);
        }
        $manager->flush();

        $repository = self::getContainer()->get(ExchangeRateRepository::class);
        foreach ([
            ['2026-12-17', '2', '0.5'],
            ['2026-11-25', '3', '0.33333'],
            ['2026-10-01', '4', '0.25'],
            ['2026-09-01', '5', '0.2'],
        ] as [$date, $forward, $reverse]) {
            $published = new \DateTimeImmutable($date.'T12:00:00Z');
            $repository->insert(new ExchangeRate($pair, $forward, $reverse, $published, $published));
        }

        $repository->insert(new ExchangeRate(
            $gbpPair,
            '0.876543210987654321',
            '1.140845',
            new \DateTimeImmutable('2026-10-15T12:00:00Z'),
            new \DateTimeImmutable('2026-10-16T12:00:00Z'),
        ));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheHomepagePromptsForAPair(): void
    {
        $this->client->loginUser($this->user);
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-live-name-value="ExchangeRateHistory"]', 'Select a currency pair');
        self::assertSelectorNotExists('[data-live-action-param="switchDirection"]');
        self::assertSelectorNotExists('#exchange-rate-history-chart');
    }

    public function testSelectionUsesThirtyDaysAndPeriodsFilterChronologicalQuotes(): void
    {
        $live = $this->liveHistory();
        $live->emit('currencyPairSelected', ['sourceCode' => 'EUR', 'targetCode' => 'USD']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-live-name-value="ExchangeRateHistory"] p[role="status"]', 'EUR to USD');
        self::assertSelectorNotExists('[data-live-action-param="switchDirection"]');
        self::assertSelectorTextSame('button[aria-pressed="true"]', '30 days');
        $component = $this->component($live);
        $this->assertSame('30', $component->period);
        $this->assertSame(['3', '2'], array_column($component->getQuotes(), 'rate'));
        $this->assertSame('2026-11-25', $component->getQuotes()[0]->publishedAt->format('Y-m-d'));

        foreach ([
            ['7 days', '7', ['2']],
            ['90 days', '90', ['4', '3', '2']],
            ['All time', 'all', ['5', '4', '3', '2']],
        ] as [$label, $period, $rates]) {
            $button = $live->render()->crawler()->filter('button[data-live-action-param="selectPeriod"]')->reduce(
                static fn (Crawler $node): bool => $label === $node->text(),
            );
            $this->assertCount(1, $button);
            $argument = json_decode((string) $button->attr('data-live-period-param'), flags: \JSON_THROW_ON_ERROR);
            $this->assertSame($period, $argument);

            $live->call('selectPeriod', ['period' => $argument]);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('button[aria-pressed="true"]', $label);
            $component = $this->component($live);
            $this->assertSame($period, $component->period);
            $this->assertSame($rates, array_column($component->getQuotes(), 'rate'));
        }
    }

    public function testDirectionUsesStoredInverseRatesAndSourceChangeClearsThePair(): void
    {
        $live = $this->liveHistory();
        $live->emit('currencyPairSelected', ['sourceCode' => 'EUR', 'targetCode' => 'USD']);
        $live->call('selectPeriod', ['period' => '90'])->emit('currencyPairSelected', ['sourceCode' => 'USD', 'targetCode' => 'EUR']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-live-name-value="ExchangeRateHistory"]', 'USD to EUR');
        $component = $this->component($live);
        $this->assertSame('90', $component->period);
        $this->assertSame(['0.25', '0.33333', '0.5'], array_column($component->getQuotes(), 'rate'));

        $live->emit('currencySourceChanged');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-live-name-value="ExchangeRateHistory"]', 'Select a currency pair');
        $component = $this->component($live);
        $this->assertNull($component->sourceCode);
        $this->assertNull($component->targetCode);
        $this->assertSame([], $component->getQuotes());
        $this->assertSame('90', $component->period);
    }

    public function testLiveResponsesKeepTheChartCanvasAndUpdateItsData(): void
    {
        $live = $this->liveHistory();
        $live->emit('currencyPairSelected', ['sourceCode' => 'EUR', 'targetCode' => 'USD']);
        $this->assertChart('USD per 1 EUR', ['2026-11-25', '2026-12-17'], ['3', '2']);

        $live->call('selectPeriod', ['period' => '7']);
        $this->assertChart('USD per 1 EUR', ['2026-12-17'], ['2']);

        $live->emit('currencyPairSelected', ['sourceCode' => 'USD', 'targetCode' => 'EUR']);
        $this->assertChart('EUR per 1 USD', ['2026-12-17'], ['0.5']);

        $live->call('selectPeriod', ['period' => 'all']);
        $this->assertChart('EUR per 1 USD', ['2026-09-01', '2026-10-01', '2026-11-25', '2026-12-17'], ['0.2', '0.25', '0.33333', '0.5']);

        $live->emit('currencyPairSelected', ['sourceCode' => 'EUR', 'targetCode' => 'GBP']);
        $this->assertChart('GBP per 1 EUR', ['2026-10-15'], ['0.876543210987654321']);

        $live->call('selectPeriod', ['period' => '30']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('button[aria-pressed="true"]', '30 days');
        self::assertSelectorTextContains('[data-live-name-value="ExchangeRateHistory"]', 'No exchange rates were published');
        self::assertSelectorNotExists('button[data-action="live#$render"]');
        self::assertSelectorNotExists('#exchange-rate-history-chart');

        $live->call('selectPeriod', ['period' => 'all']);
        $this->assertChart('GBP per 1 EUR', ['2026-10-15'], ['0.876543210987654321']);
        self::assertSelectorTextNotContains('[data-live-name-value="ExchangeRateHistory"]', 'No exchange rates were published');

        $live->emit('currencySourceChanged');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#exchange-rate-history-chart');
    }

    public function testInvalidLiveArgumentsDoNotChangeTheSelection(): void
    {
        $live = $this->liveHistory();
        $live->emit('currencyPairSelected', ['sourceCode' => 'EUR', 'targetCode' => 'USD']);

        foreach ([
            ['sourceCode' => ['EUR'], 'targetCode' => 'USD'],
            ['sourceCode' => 'EUR', 'targetCode' => 1],
            ['sourceCode' => 'EUR', 'targetCode' => 'EUR'],
            ['sourceCode' => 'eur', 'targetCode' => 'USD'],
            ['sourceCode' => 'EUR', 'targetCode' => 'QQQ'],
            ['targetCode' => 'USD'],
        ] as $arguments) {
            $live->emit('currencyPairSelected', $arguments);
            self::assertResponseIsSuccessful();
            $component = $this->component($live);
            $this->assertSame('EUR', $component->sourceCode);
            $this->assertSame('USD', $component->targetCode);
        }

        foreach ([null, ['7'], 7, '365'] as $period) {
            $live->call('selectPeriod', ['period' => $period]);
            self::assertResponseIsSuccessful();
            $this->assertSame('30', $this->component($live)->period);
        }
    }

    public function testQueryFailureKeepsTheSelectionAndAllowsRetry(): void
    {
        $live = $this->liveHistory();
        $live->emit('currencyPairSelected', ['sourceCode' => 'EUR', 'targetCode' => 'USD']);

        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement('ALTER TABLE exchange_rate RENAME TO unavailable_exchange_rate');
            $live->refresh();
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('[data-live-name-value="ExchangeRateHistory"]', 'Exchange rate history could not be loaded.');
            self::assertSelectorTextContains('[data-live-name-value="ExchangeRateHistory"]', 'EUR to USD');
            self::assertSelectorTextSame('button[data-action="live#$render"]', 'Try again');
            self::assertSelectorNotExists('#exchange-rate-history-chart');
        } finally {
            $this->connection->rollBack();
        }

        $live->refresh();
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('button[data-action="live#$render"]');
        $this->assertSame(['3', '2'], array_column($this->component($live)->getQuotes(), 'rate'));
    }

    /**
     * @param list<string> $dates
     * @param list<string> $rates
     */
    private function assertChart(string $label, array $dates, array $rates): void
    {
        self::assertResponseIsSuccessful();
        $canvas = $this->client->getCrawler()->filter('canvas#exchange-rate-history-chart[data-controller~="symfony--ux-chartjs--chart"]');
        $this->assertCount(1, $canvas);
        $payload = $canvas->attr('data-symfony--ux-chartjs--chart-view-value');
        $this->assertNotNull($payload);
        $view = json_decode($payload, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($view);
        $this->assertSame('line', $view['type']);

        $data = $view['data'];
        $this->assertIsArray($data);
        $this->assertSame($dates, $data['labels']);
        $datasets = $data['datasets'];
        $this->assertIsArray($datasets);
        $this->assertCount(1, $datasets);
        $dataset = $datasets[0];
        $this->assertIsArray($dataset);
        $this->assertSame($label, $dataset['label']);
        $this->assertSame($rates, $dataset['data']);
        if (1 === \count($rates)) {
            $this->assertGreaterThan(0, $dataset['pointRadius']);
        }

        $options = $view['options'];
        $this->assertIsArray($options);
        $this->assertSame([
            'x' => ['title' => ['display' => true, 'text' => 'Publication date']],
            'y' => ['title' => ['display' => true, 'text' => $label]],
        ], $options['scales']);
    }

    private function liveHistory(): TestLiveComponent
    {
        return $this->createLiveComponent('ExchangeRateHistory', client: $this->client)->actingAs($this->user);
    }

    private function component(TestLiveComponent $live): ExchangeRateHistory
    {
        $component = $live->component();
        $this->assertInstanceOf(ExchangeRateHistory::class, $component);

        return $component;
    }
}
