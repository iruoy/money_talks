<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class SyncResult
{
    public function __construct(
        public int $imported,
        public int $skipped,
        public int $failed,
        public int $failedFeeds = 0,
        public ?SyncFailure $failure = null,
    ) {
    }
}
