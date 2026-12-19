<?php

declare(strict_types=1);

namespace App\Conversion;

use App\ReadModel\ConversionResult;
use App\ReadModel\ExchangeRateQuote;
use Brick\Math\RoundingMode;
use Brick\Money\CurrencyConverter;
use Brick\Money\Exception\UnknownCurrencyException;
use Brick\Money\Money;

final readonly class AmountConverter
{
    public function __construct(
        private MonetaryAmountValidator $validator,
        private ExchangeRateProvider $rates,
    ) {
    }

    /**
     * @return array<string, ConversionResult> supported targets with published rates, indexed by currency code
     */
    public function convert(string $amount, string $sourceCode): array
    {
        return $this->convertAll($this->validator->validate($amount, $sourceCode));
    }

    /**
     * @return array<string, ConversionResult> supported targets with published rates, indexed by currency code
     */
    public function convertAll(Money $source): array
    {
        $snapshot = $this->rates->forSource($source->getCurrency()->getCurrencyCode());
        $converter = new CurrencyConverter($snapshot);
        $results = [];

        foreach ($snapshot->quotes as $targetCode => $quote) {
            if (($result = $this->convertQuote($converter, $source, $quote)) instanceof ConversionResult) {
                $results[$targetCode] = $result;
            }
        }

        return $results;
    }

    public function convertPair(Money $source, string $targetCode): ?ConversionResult
    {
        $snapshot = $this->rates->forPair($source->getCurrency()->getCurrencyCode(), $targetCode);
        $quote = $snapshot->quotes[$targetCode] ?? null;

        return null === $quote ? null : $this->convertQuote(new CurrencyConverter($snapshot), $source, $quote);
    }

    private function convertQuote(CurrencyConverter $converter, Money $source, ExchangeRateQuote $quote): ?ConversionResult
    {
        try {
            $converted = $converter->convert($source, $quote->targetCode, roundingMode: RoundingMode::HalfEven);
        } catch (UnknownCurrencyException) {
            // A published currency may lack the fraction digits needed for rounding.
            return null;
        }

        return new ConversionResult($converted, $quote);
    }
}
