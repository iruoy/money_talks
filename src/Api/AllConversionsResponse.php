<?php

declare(strict_types=1);

namespace App\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AllConversionsResponse
{
    /** @param list<TargetConversion> $conversions */
    public function __construct(
        public string $source,
        public string $sourceAmount,
        public array $conversions,
    ) {
    }
}
