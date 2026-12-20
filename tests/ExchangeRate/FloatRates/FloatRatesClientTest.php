<?php

declare(strict_types=1);

namespace App\Tests\ExchangeRate\FloatRates;

use App\ExchangeRate\FloatRates\FloatRatesClient;
use App\ExchangeRate\FloatRates\FloatRatesDiscoveryException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FloatRatesClientTest extends TestCase
{
    private const string ORIGIN = 'https://rates.example';

    private int $pendingRequests = 0;
    private int $peakRequests = 0;

    public function testDiscoversUniqueFeedsAndDoesNotFollowOtherUrls(): void
    {
        $index = new MockResponse(<<<'HTML'
            <base href="https://another.example/">
            <a href="https://rates.example/daily/usd.json">US Dollar</a>
            <a href='/daily/USD.json'>Duplicate US Dollar</a>
            <a href="daily/eur.json">Euro</a>
            <a href="/daily/xcg.json">Caribbean guilder</a>
            <a href="http://rates.example/daily/jpy.json">Insecure URL</a>
            <a href="https://another.example/daily/cad.json">External URL</a>
            <a href="//another.example/daily/bgn.json">External URL without scheme</a>
            <a href="https://rates.example@another.example/daily/mxn.json">External URL with user information</a>
            <a href="https://rates.example.another.example/daily/sek.json">External URL with matching prefix</a>
            <a href="/daily/../daily/chf.json">Unexpected path</a>
            <a href="/daily/gbp.json?extra=1">Unexpected query string</a>
            <!-- <a href="/daily/all.json">Commented link</a> -->
            <script>const text = '<a href="/daily/cny.json">Not a link</a>';</script>
            HTML);
        $usd = new MockResponse('{"eur":{"rate":0.12345678901234567890}}');
        $eur = new MockResponse('{"usd":{}}');
        $xcg = new MockResponse('not JSON');
        $http = new MockHttpClient([$index, $usd, $eur, $xcg]);

        $result = new FloatRatesClient($http, self::ORIGIN.'/')->fetchFeeds();

        $this->assertSame([
            'USD' => '{"eur":{"rate":0.12345678901234567890}}',
            'EUR' => '{"usd":{}}',
            'XCG' => 'not JSON',
        ], $result->bodies);
        $this->assertSame([], $result->errors);
        $this->assertSame(4, $http->getRequestsCount());
        $this->assertSame(self::ORIGIN.'/json-feeds.html', $index->getRequestUrl());
        $this->assertSame(self::ORIGIN.'/daily/usd.json', $usd->getRequestUrl());
        $this->assertSame(self::ORIGIN.'/daily/eur.json', $eur->getRequestUrl());
        $this->assertSame(self::ORIGIN.'/daily/xcg.json', $xcg->getRequestUrl());

        foreach ([$index, $usd, $eur, $xcg] as $response) {
            $this->assertSame('GET', $response->getRequestMethod());
            $this->assertSame(0, $response->getRequestOptions()['max_redirects']);
            $this->assertSame(5.0, $response->getRequestOptions()['timeout']);
            $this->assertSame(10.0, $response->getRequestOptions()['max_duration']);
        }
    }

    public function testSkipsWithdrawnCurrenciesButStillRequestsCurrentAndUnrecognizedCodes(): void
    {
        $http = new MockHttpClient([
            new MockResponse(<<<'HTML'
                <a href="/daily/byr.json">Belarusian ruble (old)</a>
                <a href="/daily/byn.json">Belarusian ruble</a>
                <a href="/daily/BGN.json">Bulgarian lev</a>
                <a href="/daily/zzz.json">New currency</a>
                HTML),
            new MockResponse('{"eur":{}}'),
            new MockResponse('invalid JSON'),
        ]);

        $result = new FloatRatesClient($http, self::ORIGIN)->fetchFeeds();

        $this->assertSame(['BYN' => '{"eur":{}}', 'ZZZ' => 'invalid JSON'], $result->bodies);
        $this->assertSame([], $result->errors);
        $this->assertSame(3, $http->getRequestsCount());
    }

    public function testConcurrentRequestsAreLimitedToSixAtATime(): void
    {
        $sources = ['usd', 'eur', 'cad', 'aud', 'nzd', 'jpy', 'cny', 'mxn'];
        $index = implode('', array_map(static fn (string $code): string => '<a href="/daily/'.$code.'.json">Feed</a>', $sources));
        $http = new MockHttpClient(function (string $method, string $url) use ($index): MockResponse {
            if (self::ORIGIN.'/json-feeds.html' === $url) {
                return new MockResponse($index);
            }

            $this->peakRequests = max($this->peakRequests, ++$this->pendingRequests);

            return new MockResponse((function (): \Generator {
                yield '{}';
                --$this->pendingRequests;
            })());
        });

        $result = new FloatRatesClient($http, self::ORIGIN)->fetchFeeds();

        $this->assertSame(array_map(strtoupper(...), $sources), array_keys($result->bodies));
        $this->assertSame([], $result->errors);
        $this->assertSame(6, $this->peakRequests);
        $this->assertSame(0, $this->pendingRequests);
    }

    public function testRetriesTransientFailuresAndRetainsOtherFeedBodies(): void
    {
        $http = new MockHttpClient([
            new MockResponse(<<<'HTML'
                <a href="/daily/usd.json">US Dollar</a>
                <a href="/daily/eur.json">Euro</a>
                <a href="/daily/cad.json">Canadian Dollar</a>
                <a href="/daily/jpy.json">Japanese Yen</a>
                <a href="/daily/gbp.json">Pound Sterling</a>
                <a href="/daily/sek.json">Swedish Krona</a>
                HTML),
            new MockResponse('temporary error', ['http_code' => 503]),
            new MockResponse('missing feed', ['http_code' => 404]),
            new MockResponse(['{"partial":', new TransportException('Transfer interrupted')]),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'https://another.example/feed']]),
            new MockResponse('', ['http_code' => 503, 'response_headers' => ['retry-after' => '300']]),
            new MockResponse('{"usd":{}}'),
            $retriedUsd = new MockResponse('{"eur":{}}'),
            $retriedCad = new MockResponse(['{"partial":', new TransportException('Transfer interrupted again')]),
        ]);

        $result = new FloatRatesClient($http, self::ORIGIN)->fetchFeeds();

        $this->assertSame(['SEK' => '{"usd":{}}', 'USD' => '{"eur":{}}'], $result->bodies);
        $this->assertSame([
            'EUR' => 'HTTP 404',
            'CAD' => 'Transfer interrupted again',
            'JPY' => 'HTTP 302',
            'GBP' => 'HTTP 503',
        ], $result->errors);
        $this->assertSame(9, $http->getRequestsCount());
        $this->assertSame(self::ORIGIN.'/daily/usd.json', $retriedUsd->getRequestUrl());
        $this->assertSame(self::ORIGIN.'/daily/cad.json', $retriedCad->getRequestUrl());
    }

    public function testIndexDownloadFailureStopsDiscoveryAfterOneRetry(): void
    {
        $attempts = 0;
        $http = new MockHttpClient(static function () use (&$attempts): MockResponse {
            ++$attempts;

            throw new TransportException('Connection failed');
        });

        try {
            new FloatRatesClient($http, self::ORIGIN)->fetchFeeds();
            self::fail('Discovery succeeded despite a transport failure.');
        } catch (FloatRatesDiscoveryException $exception) {
            $this->assertStringContainsString('Connection failed', $exception->getMessage());
            $this->assertSame(2, $attempts);
        }
    }

    public function testIndexWithoutUsableLinksFailsDiscovery(): void
    {
        $http = new MockHttpClient(new MockResponse('<a href="https://another.example/daily/usd.json">US Dollar</a>'));

        $this->expectException(FloatRatesDiscoveryException::class);
        $this->expectExceptionMessageIs('The FloatRates feed index lists no usable JSON feeds.');

        new FloatRatesClient($http, self::ORIGIN)->fetchFeeds();
    }

    public function testInsecureProviderConfigurationIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FloatRatesClient(new MockHttpClient(), 'http://rates.example');
    }
}
