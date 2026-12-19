<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Conversion\AmountConverter;
use App\Entity\AllowedIp;
use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\ExchangeRate;
use App\Entity\User;
use App\Repository\ExchangeRateRepository;
use Doctrine\Bundle\DoctrineBundle\Middleware\BacktraceDebugDataHolder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\TraceableMessageBus;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CurrencyApiTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string ALLOWED_IP = '192.0.2.29';
    private const string BLOCKED_IP = '192.0.2.30';
    private const string NOW = '2026-12-19T12:00:00Z';
    private const string JPY_RATE = '150.250000000000000000000';
    private const string EUR_RATE = '0.006616666666666666667';
    private const string KWD_RATE = '0.33375';

    private KernelBrowser $client;
    private Connection $connection;
    private BacktraceDebugDataHolder $queryLog;
    private MockHttpClient $http;
    private User $user;
    private CurrencyPair $eurJpy;

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $this->client = self::createClient(['debug' => true], ['REMOTE_ADDR' => self::ALLOWED_IP]);
        $this->client->disableReboot();
        $container = self::getContainer();
        $this->http = new MockHttpClient();
        $container->set(HttpClientInterface::class, $this->http);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $container->set('messenger.default_bus', new TraceableMessageBus($bus));
        $manager = $container->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $this->connection->beginTransaction();
        foreach (['exchange_rate', 'currency_pair', 'currency', 'allowed_ip'] as $table) {
            $this->connection->delete($table, []);
        }

        $this->user = (new User())->setUsername('currency-api-test')->setPassword('unused');
        $eur = new Currency('EUR', 'Euro');
        $gbp = new Currency('GBP', 'British Pound');
        $jpy = new Currency('JPY', 'Japanese Yen');
        $kwd = new Currency('KWD', 'Kuwaiti Dinar');
        $usd = new Currency('USD', 'US Dollar');
        $this->eurJpy = new CurrencyPair($eur, $jpy);
        $eurKwd = new CurrencyPair($eur, $kwd);
        foreach ([$this->user, new AllowedIp(self::ALLOWED_IP), $usd, $kwd, $jpy, $gbp, $eur, $this->eurJpy, $eurKwd, new CurrencyPair($eur, $gbp)] as $entity) {
            $manager->persist($entity);
        }
        $manager->flush();

        $this->insert($this->eurJpy, '123', '0.007', '2026-12-12T12:00:00Z', '2026-12-19T13:00:00Z');
        $this->insert($this->eurJpy, self::JPY_RATE, self::EUR_RATE, '2026-12-19T17:30:00+05:30');
        $this->insert($eurKwd, self::KWD_RATE, '0.8', '2026-12-18T12:00:00Z');

        $this->queryLog = $container->get('doctrine.debug_data_holder');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    #[DataProvider('routes')]
    public function testAccessControl(string $uri): void
    {
        $this->request('GET', $uri, self::BLOCKED_IP);
        $this->assertError(403);
        $this->request('GET', $uri);
        $this->assertError(401);

        $this->client->loginUser($this->user);
        $this->request('GET', $uri);
        $this->jsonResponse(200);
        $this->request('GET', $uri, self::BLOCKED_IP);
        $this->assertError(403);
        $this->request('GET', $uri);
        $this->jsonResponse(200);
    }

    #[DataProvider('routes')]
    public function testRoutesOnlyAllowGet(string $uri): void
    {
        $this->client->loginUser($this->user);
        foreach (['HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            $this->request($method, $uri);
            self::assertResponseHeaderSame('Allow', 'GET');
            if ('HEAD' === $method) {
                $this->assertApiHeaders(405);
                $this->assertSame('', $this->client->getResponse()->getContent());
            } else {
                $this->assertError(405);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function routes(): iterable
    {
        yield 'currencies' => ['/api/v1/currencies'];
        yield 'latest rates for source' => ['/api/v1/rates/EUR'];
        yield 'latest rate for pair' => ['/api/v1/rates/EUR/JPY'];
        yield 'conversions for source' => ['/api/v1/convert/EUR?amount=2'];
        yield 'conversion for pair' => ['/api/v1/convert/EUR/JPY?amount=2'];
        yield 'history' => ['/api/v1/rates/EUR/JPY/history'];
    }

    public function testCurrenciesAreListedInCodeOrder(): void
    {
        $this->client->loginUser($this->user);
        $this->request('GET', '/api/v1/currencies');

        $this->assertSame(['currencies' => [
            ['code' => 'EUR', 'name' => 'Euro'],
            ['code' => 'GBP', 'name' => 'British Pound'],
            ['code' => 'JPY', 'name' => 'Japanese Yen'],
            ['code' => 'KWD', 'name' => 'Kuwaiti Dinar'],
            ['code' => 'USD', 'name' => 'US Dollar'],
        ]], $this->jsonResponse(200, 'currencies'));
    }

    /** @param list<array{target: string, targetAmount: string, rate: string, publishedAt: string}> $expected */
    #[DataProvider('snapshots')]
    public function testLatestRateAndConversionPairsMatchTheirCollections(string $source, string $amount, string $sourceAmount, array $expected): void
    {
        $this->client->loginUser($this->user);
        $this->request('GET', '/api/v1/rates/'.$source);
        $rates = $this->jsonResponse(200, 'rates');
        $this->assertSame([
            'source' => $source,
            'rates' => array_map(static fn (array $entry): array => array_diff_key($entry, ['targetAmount' => true]), $expected),
        ], $rates);

        $this->request('GET', '/api/v1/convert/'.$source.'?amount='.$amount);
        $conversions = $this->jsonResponse(200, 'conversions');
        $this->assertSame(['source' => $source, 'sourceAmount' => $sourceAmount, 'conversions' => $expected], $conversions);

        $webResults = self::getContainer()->get(AmountConverter::class)->convert($amount, $source);
        $this->assertSame(array_column($expected, 'target'), array_keys($webResults));

        foreach ($expected as $index => $entry) {
            $target = $entry['target'];
            $this->request('GET', '/api/v1/rates/'.$source.'/'.$target);
            $this->assertSame(['source' => $rates['source'], ...$rates['rates'][$index]], $this->jsonResponse(200));
            $this->assertRateQueryForPair($source, $target);

            $this->request('GET', '/api/v1/convert/'.$source.'/'.$target.'?amount='.$amount);
            $conversion = $this->jsonResponse(200);
            $collectionEntry = $conversions['conversions'][$index];
            $this->assertSame([
                'source' => $conversions['source'],
                'target' => $collectionEntry['target'],
                'sourceAmount' => $conversions['sourceAmount'],
                'targetAmount' => $collectionEntry['targetAmount'],
                'rate' => $collectionEntry['rate'],
                'publishedAt' => $collectionEntry['publishedAt'],
            ], $conversion);
            $this->assertRateQueryForPair($source, $target);

            $webResult = $webResults[$target];
            $this->assertSame($conversion['targetAmount'], (string) $webResult->amount->getAmount());
            $this->assertSame($conversion['rate'], $webResult->quote->rate);
            $this->assertSame($conversion['publishedAt'], $webResult->quote->publishedAt->format('Y-m-d\TH:i:s\Z'));
        }
    }

    /** @return iterable<string, array{string, string, string, list<array{target: string, targetAmount: string, rate: string, publishedAt: string}>}> */
    public static function snapshots(): iterable
    {
        // 300.5 rounds to even. The reverse rate puts 300 JPY just above the 1.985 tie.
        yield 'EUR to zero and three fraction digits' => ['EUR', '2', '2.00', [
            ['target' => 'JPY', 'targetAmount' => '300', 'rate' => self::JPY_RATE, 'publishedAt' => self::NOW],
            ['target' => 'KWD', 'targetAmount' => '0.668', 'rate' => self::KWD_RATE, 'publishedAt' => '2026-12-18T12:00:00Z'],
        ]];
        yield 'JPY to two fraction digits' => ['JPY', '300', '300', [
            ['target' => 'EUR', 'targetAmount' => '1.99', 'rate' => self::EUR_RATE, 'publishedAt' => self::NOW],
        ]];
        yield 'KWD to two fraction digits' => ['KWD', '2.125', '2.125', [
            ['target' => 'EUR', 'targetAmount' => '1.70', 'rate' => '0.8', 'publishedAt' => '2026-12-18T12:00:00Z'],
        ]];
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidOrUnavailableRequests(string $path, int $status): void
    {
        $this->client->loginUser($this->user);
        $this->request('GET', '/api/v1/'.$path);
        $this->assertError($status);
    }

    /** @return iterable<string, array{string, int}> */
    public static function invalidRequests(): iterable
    {
        foreach (['convert/EUR', 'convert/EUR/JPY'] as $route) {
            foreach (['missing' => '', 'blank' => '?amount=', 'array' => '?amount[]=2', 'text' => '?amount=two', 'negative' => '?amount=-1', 'zero' => '?amount=0.00', 'exponent' => '?amount=1e2', 'decimal comma' => '?amount=1,25', 'excess precision' => '?amount=1.231'] as $name => $query) {
                yield $route.' '.$name => [$route.$query, 400];
            }
        }

        yield 'source amount precision depends on source currency' => ['convert/JPY/EUR?amount=1.1', 400];
        foreach (['rates/%s', 'convert/%s?amount=2', 'rates/%s/JPY', 'convert/%s/JPY?amount=2', 'rates/%s/JPY/history'] as $route) {
            yield $route.' malformed source' => [sprintf($route, 'eur'), 400];
            yield $route.' unknown source' => [sprintf($route, 'ZZZ'), 404];
        }
        foreach (['rates/EUR/%s', 'convert/EUR/%s?amount=2', 'rates/EUR/%s/history'] as $route) {
            yield $route.' malformed target' => [sprintf($route, 'JP1'), 400];
            yield $route.' unknown target' => [sprintf($route, 'ZZZ'), 404];
            yield $route.' identical currencies' => [sprintf($route, 'EUR'), 400];
        }
        foreach (['days=all', 'days=8', 'days=07', 'days=', 'days[]=7'] as $query) {
            yield 'invalid history period '.$query => ['rates/EUR/JPY/history?'.$query, 400];
        }

        yield 'known currencies without a history pair' => ['rates/EUR/USD/history', 404];
        yield 'no latest quote for an existing pair' => ['rates/EUR/GBP', 503];
        yield 'no latest quote for an absent pair' => ['rates/EUR/USD', 503];
        yield 'no source rates' => ['rates/GBP', 503];
        yield 'no pair conversion' => ['convert/EUR/GBP?amount=2', 503];
        yield 'no source conversions' => ['convert/GBP?amount=2', 503];
    }

    public function testEmptyHistoryForExistingPair(): void
    {
        $this->client->loginUser($this->user);
        $this->request('GET', '/api/v1/rates/EUR/GBP/history');

        $this->assertSame(['source' => 'EUR', 'target' => 'GBP', 'rates' => []], $this->jsonResponse(200, 'rates'));
        $this->assertRateQueryForPair('EUR', 'GBP');
    }

    /** @param array<string, string> $publications */
    #[DataProvider('historyWindows')]
    public function testHistoryIncludesBothBoundsInPublicationOrder(string $query, string $source, string $target, array $publications): void
    {
        foreach ([
            ['2026-12-19T12:00:01Z', '9', '0.11'],
            ['2026-11-19T11:59:59Z', '2', '0.5'],
            ['2026-09-20T12:00:00Z', '1', '1'],
            ['2026-12-12T11:59:59Z', '4', '0.25'],
            ['2026-09-20T11:59:59Z', '8', '0.125'],
            ['2026-11-19T12:00:00Z', '3', '0.3'],
        ] as [$date, $forward, $reverse]) {
            $this->insert($this->eurJpy, $forward, $reverse, $date);
        }
        $this->client->loginUser($this->user);
        $this->request('GET', '/api/v1/rates/'.$source.'/'.$target.'/history'.$query);

        $this->assertSame([
            'source' => $source,
            'target' => $target,
            'rates' => array_map(static fn (string $rate, string $date): array => ['rate' => $rate, 'publishedAt' => $date], $publications, array_keys($publications)),
        ], $this->jsonResponse(200, 'rates'));
        $this->assertRateQueryForPair($source, $target);
    }

    /** @return iterable<string, array{string, string, string, array<string, string>}> */
    public static function historyWindows(): iterable
    {
        $week = ['2026-12-12T12:00:00Z' => '123', self::NOW => self::JPY_RATE];
        $month = ['2026-11-19T12:00:00Z' => '3', '2026-12-12T11:59:59Z' => '4', ...$week];
        yield 'default' => ['', 'EUR', 'JPY', $month];
        yield '7 days' => ['?days=7', 'EUR', 'JPY', $week];
        yield '30 days' => ['?days=30', 'EUR', 'JPY', $month];
        yield '90 days in reverse' => ['?days=90', 'JPY', 'EUR', [
            '2026-09-20T12:00:00Z' => '1',
            '2026-11-19T11:59:59Z' => '0.5',
            '2026-11-19T12:00:00Z' => '0.3',
            '2026-12-12T11:59:59Z' => '0.25',
            '2026-12-12T12:00:00Z' => '0.007',
            self::NOW => self::EUR_RATE,
        ]];
    }

    private function insert(CurrencyPair $pair, string $forward, string $reverse, string $date, ?string $retrieved = null): void
    {
        self::getContainer()->get(ExchangeRateRepository::class)->insert(new ExchangeRate(
            $pair,
            $forward,
            $reverse,
            new \DateTimeImmutable($date),
            new \DateTimeImmutable($retrieved ?? $date),
        ));
    }

    private function request(string $method, string $uri, string $ip = self::ALLOWED_IP): void
    {
        $this->queryLog->reset();
        $this->client->request($method, $uri, server: ['REMOTE_ADDR' => $ip]);

        $this->assertSame(0, $this->http->getRequestsCount(), 'API requests must not fetch external exchange rates.');
    }

    private function assertRateQueryForPair(string $source, string $target): void
    {
        $queries = array_values(array_filter(
            $this->queryLog->getData()['default'] ?? [],
            static fn (array $query): bool => \is_string($query['sql']) && str_contains($query['sql'], 'exchange_rate'),
        ));
        $this->assertCount(1, $queries);
        ['sql' => $sql, 'params' => $params] = $queries[0];
        $this->assertIsArray($params);
        // DBAL replaces named parameters with positional placeholders before logging.
        $this->assertSame(1, preg_match('/WHERE p\.first_currency_code = (\?)\s+AND p\.second_currency_code = \?/i', $sql, $matches, \PREG_OFFSET_CAPTURE));
        $position = substr_count(substr($sql, 0, $matches[1][1]), '?');
        $this->assertSame([min($source, $target), max($source, $target)], \array_slice($params, $position, 2));
    }

    private function assertError(int $status): void
    {
        [$code, $message] = match ($status) {
            400 => ['invalid_request', 'The request parameters are invalid.'],
            401 => ['unauthorized', 'Authentication is required.'],
            403 => ['forbidden', 'Access is denied.'],
            404 => ['not_found', 'The requested resource was not found.'],
            405 => ['method_not_allowed', 'Only GET requests are allowed.'],
            503 => ['service_unavailable', 'The service is temporarily unavailable.'],
            default => throw new \LogicException('No test expectation for status '.$status),
        };
        $this->assertSame(['code' => $code, 'message' => $message], $this->jsonResponse($status));
    }

    /** @return array<array-key, mixed> */
    private function jsonResponse(int $status, ?string $listField = null): array
    {
        $this->assertApiHeaders($status);
        $content = $this->client->getResponse()->getContent();
        $this->assertIsString($content);
        $object = json_decode($content, flags: \JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $object);
        if (null !== $listField) {
            $this->assertIsArray($object->{$listField} ?? null);
        }
        $decoded = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function assertApiHeaders(int $status): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertResponseNotHasHeader('Location');
        $headers = $this->client->getResponse()->headers;
        $this->assertTrue($headers->hasCacheControlDirective('private'));
        $this->assertTrue($headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($headers->hasCacheControlDirective('public'));
    }
}
