<?php

declare(strict_types=1);

namespace App\ReadModel;

use Brick\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ConversionResult
{
    public function __construct(
        public Money $amount,
        public ExchangeRateQuote $quote,
    ) {
    }
}
