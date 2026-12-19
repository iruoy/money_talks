<?php

declare(strict_types=1);

namespace App\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class TargetConversion
{
    public function __construct(
        public string $target,
        public string $targetAmount,
        public string $rate,
        public \DateTimeImmutable $publishedAt,
    ) {
    }
}
