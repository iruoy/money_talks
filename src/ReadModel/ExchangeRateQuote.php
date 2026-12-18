<?php

declare(strict_types=1);

namespace App\ReadModel;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ExchangeRateQuote
{
    public function __construct(
        public string $sourceCode,
        public string $targetCode,
        public string $rate,
        public \DateTimeImmutable $publishedAt,
        public \DateTimeImmutable $retrievedAt,
    ) {
    }
}
