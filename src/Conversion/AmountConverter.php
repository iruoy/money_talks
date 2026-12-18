<?php

declare(strict_types=1);

namespace App\Conversion;

use App\ReadModel\ConversionResult;
use Brick\Math\RoundingMode;
use Brick\Money\CurrencyConverter;
use Brick\Money\Exception\UnknownCurrencyException;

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
        $source = $this->validator->validate($amount, $sourceCode);
        $snapshot = $this->rates->forSource($sourceCode);
        $converter = new CurrencyConverter($snapshot);
        $results = [];

        foreach ($snapshot->quotes as $targetCode => $quote) {
            try {
                $converted = $converter->convert($source, $targetCode, roundingMode: RoundingMode::HalfEven);
            } catch (UnknownCurrencyException) {
                // A published currency may lack the fraction digits needed for rounding.
                continue;
            }

            $results[$targetCode] = new ConversionResult($converted, $quote);
        }

        return $results;
    }
}
