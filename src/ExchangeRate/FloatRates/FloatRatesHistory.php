<?php

declare(strict_types=1);

namespace App\ExchangeRate\FloatRates;

use Symfony\Component\Serializer\Encoder\XmlEncoder;

final readonly class FloatRatesHistory
{
    /**
     * @param list<array{target: string, rate: string, inverse: string}> $quotes
     * @param list<string>                                               $roundedToZero
     */
    private function __construct(
        public string $source,
        public \DateTimeImmutable $publishedAt,
        public array $quotes,
        public array $roundedToZero,
    ) {
    }

    public static function fromXml(string $xml, string $source, \DateTimeImmutable $requested): self
    {
        $feed = new XmlEncoder()->decode($xml, 'xml', [XmlEncoder::FORCE_COLLECTION => ['item']]);
        if (!\is_array($feed) || ($feed['baseCurrency'] ?? null) !== $source || !\is_string($feed['pubDate'] ?? null)
            || !\is_array($feed['item'] ?? null) || [] === $feed['item']) {
            throw new \UnexpectedValueException('Invalid FloatRates history feed.');
        }

        // The channel reports a date only. A weekend lookup can return the previous Friday.
        $published = \DateTimeImmutable::createFromFormat('!D, j M Y', $feed['pubDate'], new \DateTimeZone('UTC'));
        if (false === $published || $published->format('D, j M Y') !== $feed['pubDate'] || $published > $requested) {
            throw new \UnexpectedValueException('Invalid FloatRates publication date.');
        }

        $quotes = $roundedToZero = [];
        foreach ($feed['item'] as $item) {
            if (!\is_array($item) || ($item['baseCurrency'] ?? null) !== $source) {
                throw new \UnexpectedValueException('Invalid FloatRates base currency.');
            }
            $target = $item['targetCurrency'] ?? null;
            if (!\is_string($target) || 1 !== preg_match('/\A[A-Z]{3}\z/', $target)) {
                throw new \UnexpectedValueException('Invalid FloatRates currency pair.');
            }
            if ($source === $target) {
                continue;
            }

            $rate = self::decimal($item['exchangeRate'] ?? null);
            $inverse = self::decimal($item['inverseRate'] ?? null);
            if (null === $rate || null === $inverse) {
                $roundedToZero[] = $target;
                continue;
            }
            if (isset($quotes[$target])) {
                throw new \UnexpectedValueException('Duplicate FloatRates target currency.');
            }

            $quotes[$target] = ['target' => $target, 'rate' => $rate, 'inverse' => $inverse];
        }

        if ([] === $quotes) {
            throw new \UnexpectedValueException('No usable historical rates.');
        }

        return new self($source, $published, array_values($quotes), $roundedToZero);
    }

    private static function decimal(mixed $value): ?string
    {
        if (!\is_string($value) || 1 !== preg_match('/\A(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:\.[0-9]+)?\z/', $value)) {
            throw new \UnexpectedValueException('Invalid historical exchange rate.');
        }

        return 1 === preg_match('/[1-9]/', $value) ? str_replace(',', '', $value) : null;
    }
}
