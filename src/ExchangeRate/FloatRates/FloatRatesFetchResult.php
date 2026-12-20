<?php

namespace App\ExchangeRate\FloatRates;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class FloatRatesFetchResult
{
    /**
     * @param array<string, string> $bodies Raw response bodies keyed by uppercase source code
     * @param array<string, string> $errors Download failures keyed by uppercase source code
     */
    public function __construct(
        public array $bodies,
        public array $errors,
    ) {
    }
}
