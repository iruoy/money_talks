<?php

declare(strict_types=1);

namespace App\Conversion;

use App\ReadModel\ExchangeRateQuote;
use Brick\Math\BigDecimal;
use Brick\Money\Currency;
use Brick\Money\ExchangeRateProvider;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ExchangeRateSnapshot implements ExchangeRateProvider
{
    /** @var array<string, ExchangeRateQuote> Quotes indexed by target currency code. */
    public array $quotes;

    /** @param list<ExchangeRateQuote> $quotes */
    public function __construct(public string $sourceCode, array $quotes)
    {
        $byTarget = [];
        foreach ($quotes as $quote) {
            $byTarget[$quote->targetCode] = $quote;
        }

        $this->quotes = $byTarget;
    }

    #[\Override]
    public function getExchangeRate(Currency $sourceCurrency, Currency $targetCurrency, array $dimensions = []): ?BigDecimal
    {
        if ([] !== $dimensions || $this->sourceCode !== $sourceCurrency->getCurrencyCode()) {
            return null;
        }

        $quote = $this->quotes[$targetCurrency->getCurrencyCode()] ?? null;

        return null === $quote ? null : BigDecimal::of($quote->rate);
    }
}
