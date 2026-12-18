<?php

declare(strict_types=1);

namespace App\Tests\ExchangeRate\FloatRates;

use App\ExchangeRate\FloatRates\FloatRatesClient;
use App\ExchangeRate\FloatRates\FloatRatesParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class FloatRatesParserTest extends KernelTestCase
{
    private FloatRatesParser $parser;

    protected function setUp(): void
    {
        $this->parser = new FloatRatesParser(
            self::getContainer()->get(DenormalizerInterface::class),
            self::getContainer()->get(ValidatorInterface::class),
        );
    }

    public function testParsesDownloadedFeedsAndKeepsValidObservations(): void
    {
        $http = new MockHttpClient([
            new MockResponse('<a href="/daily/usd.json">USD</a><a href="/daily/cad.json">CAD</a>'),
            new MockResponse((string) file_get_contents(__DIR__.'/fixtures/usd.json')),
            new MockResponse((string) file_get_contents(__DIR__.'/fixtures/mixed.json')),
        ]);
        $feeds = new FloatRatesClient($http, 'https://rates.example')->fetchFeeds();
        $usd = $this->parser->parse('USD', $feeds->bodies['USD']);

        $this->assertSame([], $usd->errors);
        $this->assertCount(2, $usd->observations);
        $cad = $usd->observations[1];
        $this->assertSame('USD', $cad->sourceCode);
        $this->assertSame('CAD', $cad->targetCode);
        $this->assertSame('Canadian Dollar', $cad->targetName);
        $this->assertSame('1.44288922', $cad->rate);
        $this->assertSame('0.69305390', $cad->inverseRate);
        $this->assertSame('2026-12-18T22:55:02+00:00', $cad->publishedAt->format('c'));

        $mixed = $this->parser->parse('CAD', $feeds->bodies['CAD']);
        $this->assertCount(2, $mixed->errors);
        $this->assertCount(2, $mixed->observations);
        $this->assertSame('1.123456789012345678901234567890', $mixed->observations[0]->rate);
        $this->assertSame('8.9012345678901234567890E-1', $mixed->observations[0]->inverseRate);
        $this->assertSame('7.8000e-1', $mixed->observations[1]->rate);
        $this->assertSame('1.2800E+0', $mixed->observations[1]->inverseRate);
    }

    #[DataProvider('invalidFeeds')]
    public function testRejectsInvalidFeed(string $source, string $body): void
    {
        $result = $this->parser->parse($source, $body);

        $this->assertSame([], $result->observations);
        $this->assertCount(1, $result->errors);
    }

    public static function invalidFeeds(): \Generator
    {
        foreach (['', '<html>', '{}', '[]', 'null', '[{},{}]', '{"eur":{"rate":01},"cad":{}}'] as $body) {
            yield ['USD', $body];
        }

        $valid = '{"eur":{"code":"EUR","alphaCode":"EUR","name":"Euro","rate":"0.9","inverseRate":"1.1","date":"Fri, 18 Dec 2026 22:55:02 GMT"}}';
        foreach (['usd', 'US', 'US1', 'EUR'] as $source) {
            yield [$source, $valid];
        }

        foreach ([
            ['eur', 'cad'],
            ['EUR', 'eur'],
            ['"alphaCode":"EUR"', '"alphaCode":"USD"'],
            ['"name":"Euro",', ''],
            ['"Euro"', '" "'],
            ['"Euro"', '123'],
            ['"0.9"', 'true'],
            ['"0.9"', '[]'],
            ['"0.9"', 'null'],
            ['0.9', '0.00e+9'],
            ['0.9', 'NaN'],
            ['0.9', '1e'],
            ['1.1', '-1'],
            ['1.1', '0'],
            ['18 Dec', '32 Dec'],
            ['Fri', 'Sat'],
            ['22:55:02', '22:65:02'],
            [' GMT', ''],
        ] as [$field, $replacement]) {
            yield $field.' -> '.$replacement => ['USD', str_replace($field, $replacement, $valid)];
        }
    }
}
