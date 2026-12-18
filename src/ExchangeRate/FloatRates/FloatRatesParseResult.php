<?php

declare(strict_types=1);

namespace App\ExchangeRate\FloatRates;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class FloatRatesParseResult
{
    /**
     * @param list<FloatRatesObservation> $observations
     * @param list<string>                $errors       One error per rejected entry, or one for an invalid feed
     */
    public function __construct(
        public array $observations,
        public array $errors,
    ) {
    }
}
