<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ImportExchangeRateHistoryCommand;
use App\ExchangeRate\FloatRates\FloatRatesClient;
use App\ExchangeRate\LockedExchangeRateSynchronizer;
use App\Repository\ExchangeRateImport;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class ImportExchangeRateHistoryCommandTest extends KernelTestCase
{
    private const string XML = <<<'XML'
        <channel>
            <baseCurrency>EUR</baseCurrency><pubDate>Fri, 11 Dec 2026</pubDate>
            <item><baseCurrency>EUR</baseCurrency><targetCurrency>EUR</targetCurrency><exchangeRate>1.000000</exchangeRate><inverseRate>1.000000</inverseRate></item>
            <item><baseCurrency>EUR</baseCurrency><targetCurrency>CHF</targetCurrency><exchangeRate>1.667201</exchangeRate><inverseRate>0.599808</inverseRate></item>
            <item><baseCurrency>EUR</baseCurrency><targetCurrency>IDR</targetCurrency><exchangeRate>19,811.343710</exchangeRate><inverseRate>0.000050</inverseRate></item>
            <item><baseCurrency>EUR</baseCurrency><targetCurrency>IRR</targetCurrency><exchangeRate>2,146,151.676421</exchangeRate><inverseRate>0.000000</inverseRate></item>
        </channel>
        XML;

    private Connection $connection;
    private LockFactory $locks;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->locks = new LockFactory(new InMemoryStore());
        // Czech sorts CH after H, but currency pairs always use byte order.
        self::getContainer()->get(ExchangeRateImport::class)->store(
            ['CHF' => 'CHF', 'EUR' => 'EUR', 'IDR' => 'IDR', 'IRR' => 'IRR'],
            [
                ['first' => 'CHF', 'second' => 'EUR', 'published' => '2026-12-18T16:00:00Z', 'forward' => '0.6', 'reverse' => '1.66'],
                ['first' => 'EUR', 'second' => 'IDR', 'published' => '2026-12-18T16:00:00Z', 'forward' => '19000', 'reverse' => '0.00005'],
                ['first' => 'EUR', 'second' => 'IRR', 'published' => '2026-12-18T16:00:00Z', 'forward' => '2000000', 'reverse' => '0.0000005'],
            ],
            new \DateTimeImmutable('2026-12-18T17:00:00Z'),
        );
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testImportsBothDirectionsOnceUsingTheReportedDateAndSkipsRoundedZeros(): void
    {
        $sunday = new MockResponse(self::XML);
        $thursday = new MockResponse(str_replace('Fri, 11', 'Thu, 10', self::XML));
        $http = new MockHttpClient([$sunday, $thursday, new MockResponse(self::XML)]);
        $tester = $this->tester($http);
        $this->assertSame(Command::SUCCESS, $tester->execute(['source' => 'eur', 'from' => '2026-12-10', 'to' => '2026-12-13']));
        $this->assertStringContainsString('Imported: 4', $tester->getDisplay());
        $this->assertSame(1, substr_count($tester->getDisplay(), 'IRR'));
        $this->assertSame(2, $http->getRequestsCount());
        $this->assertSame('https://rates.example/historical-exchange-rates.html?currency_date=2026-12-13&base_currency_code=EUR&format_type=xml', $sunday->getRequestUrl());
        $this->assertStringContainsString('currency_date=2026-12-10', $thursday->getRequestUrl());
        $this->assertSame(Command::SUCCESS, $tester->execute(['source' => 'EUR', 'from' => '2026-12-11']));
        $this->assertStringContainsString('Imported: 0', $tester->getDisplay());
        $this->assertSame(7, $this->connection->fetchOne('SELECT count(*) FROM exchange_rate'));
        $this->assertSame([
            ['CHF', 'EUR', '0.599808', '1.667201', false, true],
            ['EUR', 'IDR', '19811.343710', '0.000050', true, false],
        ], $this->connection->fetchAllNumeric(<<<'SQL'
            SELECT first_currency_code, second_currency_code, first_to_second, second_to_first, first_direct, second_direct
            FROM exchange_rate JOIN currency_pair ON currency_pair_id = id
            WHERE published_at = '2026-12-11T00:00:00Z' ORDER BY first_currency_code COLLATE "C"
            SQL));
    }

    public function testReportsProgressEvenWhenNoQuotesRoundToZero(): void
    {
        $xml = str_replace('0.000000', '0.000001', self::XML);
        $tester = $this->tester(new MockHttpClient([
            new MockResponse($xml),
            new MockResponse(str_replace('Fri, 11', 'Thu, 10', $xml)),
        ]));

        $this->assertSame(Command::SUCCESS, $tester->execute(['source' => 'EUR', 'from' => '2026-12-10', 'to' => '2026-12-11']));
        $this->assertStringContainsString('Fetching EUR for 2026-12-11', $tester->getDisplay());
        $this->assertStringContainsString('Fetching EUR for 2026-12-10 (imported: 3, skipped: 0)', $tester->getDisplay());
        $this->assertStringContainsString('Imported: 6, skipped: 0.', $tester->getDisplay());
    }

    public function testNeverAddsASecondQuoteForADayOrChangesTheLatestQuote(): void
    {
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO exchange_rate (currency_pair_id, published_at, retrieved_at, first_to_second, second_to_first)
            SELECT currency_pair_id, '2026-12-17T14:00:00Z', retrieved_at, first_to_second, second_to_first
            FROM exchange_rate
            SQL);
        $http = new MockHttpClient([
            new MockResponse(str_replace('Fri, 11', 'Sat, 19', self::XML)),
            new MockResponse(str_replace('Fri, 11', 'Fri, 18', self::XML)),
            new MockResponse(str_replace('Fri, 11', 'Thu, 17', self::XML)),
            new MockResponse(self::XML),
        ]);
        $tester = $this->tester($http);
        $this->assertSame(Command::SUCCESS, $tester->execute(['source' => 'EUR', 'from' => '2026-12-12', 'to' => '2026-12-19']));
        $this->assertSame(6, $this->connection->fetchOne('SELECT count(*) FROM exchange_rate'));
    }

    public function testDownloadFailurePreservesCompletedDatesAndReleasesTheLock(): void
    {
        $tester = $this->tester(new MockHttpClient([
            new MockResponse(self::XML),
            new MockResponse('', ['http_code' => 404]),
        ]));
        $this->assertSame(Command::FAILURE, $tester->execute(['source' => 'EUR', 'from' => '2026-12-10', 'to' => '2026-12-11']));
        $this->assertStringContainsString('2026-12-10', $tester->getDisplay());
        $this->assertStringContainsString('HTTP 404', $tester->getDisplay());
        $this->assertSame(5, $this->connection->fetchOne('SELECT count(*) FROM exchange_rate'));
        $this->assertTrue($this->locks->createLock(LockedExchangeRateSynchronizer::LOCK_RESOURCE)->acquire());
    }

    #[DataProvider('badFeeds')]
    public function testRejectsUnusableFeeds(string $xml): void
    {
        $tester = $this->tester(new MockHttpClient(new MockResponse($xml)));
        $this->assertSame(Command::FAILURE, $tester->execute(['source' => 'EUR', 'from' => '2026-12-11']));
        $this->assertSame(3, $this->connection->fetchOne('SELECT count(*) FROM exchange_rate'));
    }

    /** @return iterable<string, array{string}> */
    public static function badFeeds(): iterable
    {
        yield 'malformed XML' => ['<channel>'];
        yield 'malformed item' => [str_replace('<item>', '<item>invalid</item><item>', self::XML)];
        yield 'different base' => [str_replace('EUR', 'USD', self::XML)];
        yield 'date after request' => [str_replace('Fri, 11', 'Fri, 18', self::XML)];
        yield 'invalid grouping' => [str_replace('19,811', '19,81', self::XML)];
    }

    public function testInvalidInputAndConcurrentSynchronizationDoNotMakeRequests(): void
    {
        $http = new MockHttpClient();
        $tester = $this->tester($http);
        foreach ([
            ['source' => 'EU', 'from' => '2026-12-11'],
            ['source' => 'EUR', 'from' => '2026-02-30'],
            ['source' => 'EUR', 'from' => '2026-12-11', 'to' => '2026-12-10'],
            ['source' => 'EUR', 'from' => '2026-12-20'],
        ] as $input) {
            $this->assertSame(Command::INVALID, $tester->execute($input));
        }

        $lock = $this->locks->createLock(LockedExchangeRateSynchronizer::LOCK_RESOURCE);
        $this->assertTrue($lock->acquire());
        $this->assertSame(75, $tester->execute(['source' => 'EUR', 'from' => '2026-12-11']));
        $this->assertSame(0, $http->getRequestsCount());
    }

    private function tester(MockHttpClient $http): CommandTester
    {
        return new CommandTester(new ImportExchangeRateHistoryCommand(
            new FloatRatesClient($http, 'https://rates.example'),
            self::getContainer()->get(ExchangeRateImport::class),
            new MockClock('2026-12-20 12:00:00 UTC'),
            $this->locks,
        ));
    }
}
