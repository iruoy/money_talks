<?php

declare(strict_types=1);

namespace App\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PairConversionResponse
{
    public function __construct(
        public string $source,
        public string $target,
        public string $sourceAmount,
        public string $targetAmount,
        public string $rate,
        public \DateTimeImmutable $publishedAt,
    ) {
    }
}
