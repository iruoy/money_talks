<?php

declare(strict_types=1);

namespace App\Entity;

final readonly class ExchangeRate
{
    public function __construct(
        public CurrencyPair $pair,
        public string $firstToSecond,
        public string $secondToFirst,
        public \DateTimeImmutable $publishedAt,
        public \DateTimeImmutable $retrievedAt,
    ) {
        foreach ([$firstToSecond, $secondToFirst] as $quote) {
            if (1 !== preg_match('/\A([0-9]+(?:\.[0-9]+)?)(?:[eE][+-]?[0-9]+)?\z/', $quote, $matches)
                || 1 !== preg_match('/[1-9]/', $matches[1])) {
                throw new \InvalidArgumentException('Each exchange rate must be a positive finite decimal.');
            }
        }
    }
}
