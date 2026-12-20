<?php

declare(strict_types=1);

namespace App\ExchangeRate\FloatRates;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class FloatRatesObservation
{
    public function __construct(
        public string $sourceCode,
        public string $targetCode,
        public string $targetName,
        public string $rate,
        public string $inverseRate,
        public \DateTimeImmutable $publishedAt,
    ) {
    }
}
