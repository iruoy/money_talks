<?php

declare(strict_types=1);

namespace App\Tests\ExchangeRate;

use App\ExchangeRate\ExchangeRateSynchronizer;
use App\ExchangeRate\FloatRates\FloatRatesClient;
use App\ExchangeRate\FloatRates\FloatRatesParser;
use App\ExchangeRate\SyncFailure;
use App\ExchangeRate\SyncResult;
use App\Repository\ExchangeRateImport;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ExchangeRateSynchronizerTest extends KernelTestCase
{
    private const string INDEX = '<a href="/daily/usd.json">USD</a><a href="/daily/eur.json">EUR</a>';
    private const string USD = '{"eur":{"code":"EUR","name":"Euro","rate":0.90000000000000000001,"inverseRate":1.11,"date":"Fri, 18 Dec 2026 22:55:02 GMT"}}';
    private const string EUR = '{"usd":{"code":"USD","name":"US Dollar","rate":1.11000000000000000002,"inverseRate":0.90,"date":"Fri, 18 Dec 2026 22:55:02 GMT"}}';

    private Connection $connection;
    private TestHandler $logs;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->logs = new TestHandler();
        $this->clock = new MockClock('2026-12-19 10:00:00 UTC');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    #[DataProvider('feedOrders')]
    public function testCombinesOppositeFeedsBeforeWritingAndSkipsRepeats(string $index, string $first, string $second): void
    {
        $this->assertEquals(new SyncResult(1, 0, 0), $this->sync($index, $first, $second));
        $this->assertTrue($this->logs->hasWarningThatContains('Conflicting'));
        $this->assertSame([['EUR', 'USD', '1.11000000000000000002', '0.90000000000000000001']], $this->quotes());

        $this->clock->sleep(60);
        $this->assertEquals(new SyncResult(0, 1, 0), $this->sync($index, $first, $second));
        $this->assertSame([['EUR', 'USD', '1.11000000000000000002', '0.90000000000000000001']], $this->quotes());
        $this->assertSame('2026-12-19 10:00:00', $this->connection->fetchOne("SELECT retrieved_at AT TIME ZONE 'UTC' FROM exchange_rate"));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function feedOrders(): iterable
    {
        yield 'USD first' => [self::INDEX, self::USD, self::EUR];
        yield 'EUR first' => ['<a href="/daily/eur.json">EUR</a><a href="/daily/usd.json">USD</a>', self::EUR, self::USD];
    }

    public function testIncompleteEntryDoesNotDiscardItsValidSiblingOrCreateCurrency(): void
    {
        $body = <<<'JSON'
            {
                "eur": {"code":"EUR","name":"Euro","rate":0.9,"inverseRate":1.11,"date":"Fri, 18 Dec 2026 22:55:02 GMT"},
                "cad": {"code":"CAD","name":"Canadian Dollar","rate":1.42,"date":"Fri, 18 Dec 2026 22:55:02 GMT"}
            }
            JSON;

        $this->assertEquals(new SyncResult(1, 0, 1, 1, SyncFailure::Feed), $this->sync('<a href="/daily/usd.json">USD</a>', $body));
        $this->assertTrue($this->logs->hasWarningThatContains('Rejected FloatRates data'));
        $this->assertSame([['EUR', 'USD', '1.11', '0.9']], $this->quotes());
        $this->assertSame(['EUR', 'USD'], $this->connection->fetchFirstColumn('SELECT code FROM currency ORDER BY code'));
    }

    public function testPartialDownloadCanBeCompletedButCannotReplaceDirectQuotes(): void
    {
        $missing = new MockResponse('', ['http_code' => 404]);
        $this->assertEquals(new SyncResult(1, 0, 1, 1, SyncFailure::Feed), $this->sync(self::INDEX, self::USD, $missing));
        $this->assertTrue($this->logs->hasErrorThatContains('download failed'));
        $this->assertSame([['EUR', 'USD', '1.11', '0.90000000000000000001']], $this->quotes());

        $this->assertEquals(new SyncResult(1, 0, 0), $this->sync(self::INDEX, self::USD, self::EUR));
        $this->assertSame('US Dollar', $this->connection->fetchOne("SELECT name FROM currency WHERE code = 'USD'"));
        $this->assertEquals(new SyncResult(0, 1, 1, 1, SyncFailure::Feed), $this->sync(self::INDEX, 'invalid', self::EUR));
        $this->assertTrue($this->logs->hasWarningThatContains('Rejected'));
        $this->assertEquals(new SyncResult(0, 0, 1, failure: SyncFailure::Discovery), $this->sync(''));
        $this->assertTrue($this->logs->hasErrorThatContains('discovery failed'));
        $this->assertSame([['EUR', 'USD', '1.11000000000000000002', '0.90000000000000000001']], $this->quotes());
    }

    public function testDifferentPublicationInstantsKeepTheirOwnInverseQuotes(): void
    {
        $later = str_replace('22:55:02', '22:55:03', self::EUR);
        $this->assertEquals(new SyncResult(2, 0, 0), $this->sync(self::INDEX, self::USD, $later));
        $this->assertFalse($this->logs->hasWarningRecords());
        $this->assertSame([
            ['EUR', 'USD', '1.11', '0.90000000000000000001'],
            ['EUR', 'USD', '1.11000000000000000002', '0.90'],
        ], $this->quotes());
    }

    public function testEquivalentDecimalsAgreeAndLaterConflictsDoNotReplaceDirectQuotes(): void
    {
        $usd = str_replace('0.90000000000000000001', '9e-1', self::USD);
        $eur = str_replace('1.11000000000000000002', '1.110', self::EUR);
        $this->assertEquals(new SyncResult(1, 0, 0), $this->sync(self::INDEX, $usd, $eur));
        $this->assertFalse($this->logs->hasWarningRecords());

        $this->assertEquals(new SyncResult(0, 1, 1, 1, SyncFailure::Feed), $this->sync(self::INDEX, self::USD, 'invalid'));
        $this->assertTrue($this->logs->hasWarningThatContains('Conflicting'));
        $this->assertSame([['EUR', 'USD', '1.110', '0.9']], $this->quotes());
    }

    public function testDatabaseFailureRollsBackCurrenciesAndPairs(): void
    {
        $overflow = str_replace('1.11,', '1e131072,', self::USD);
        $this->assertEquals(new SyncResult(0, 0, 2, 1, SyncFailure::Storage), $this->sync(self::INDEX, $overflow, 'invalid'));
        $this->assertTrue($this->logs->hasErrorThatContains('Could not store'));
        $this->assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM currency'));
        $this->assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM currency_pair'));
    }

    private function sync(string|MockResponse ...$responses): SyncResult
    {
        $http = new MockHttpClient(array_map(static fn (string|MockResponse $response): MockResponse => \is_string($response) ? new MockResponse($response) : $response, $responses));
        $logger = new Logger('test', [$this->logs]);

        return new ExchangeRateSynchronizer(
            new FloatRatesClient($http, 'https://rates.example'),
            new FloatRatesParser(
                self::getContainer()->get(DenormalizerInterface::class),
                self::getContainer()->get(ValidatorInterface::class),
            ),
            new ExchangeRateImport($this->connection, $logger),
            $this->clock,
            $logger,
        )->synchronize();
    }

    /** @return list<list<mixed>> */
    private function quotes(): array
    {
        return $this->connection->fetchAllNumeric(<<<'SQL'
            SELECT first_currency_code, second_currency_code, first_to_second, second_to_first
            FROM exchange_rate JOIN currency_pair ON currency_pair_id = id
            ORDER BY published_at
            SQL);
    }
}
