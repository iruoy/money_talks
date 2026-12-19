<?php

declare(strict_types=1);

namespace App\Conversion;

use Brick\Math\BigDecimal;
use Brick\Money\Currency;
use Brick\Money\Exception\UnknownCurrencyException;
use Brick\Money\Money;

final class MonetaryAmountValidator
{
    /**
     * @throws \InvalidArgumentException if the amount is invalid or the source currency metadata is unsupported
     */
    public function validate(string $amount, string $sourceCode): Money
    {
        if (1 !== preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $amount)) {
            throw new \InvalidArgumentException('The amount must be a positive number. Use a period as the decimal separator.');
        }

        $decimal = BigDecimal::of($amount);

        if ($decimal->isZero()) {
            throw new \InvalidArgumentException('The amount must be greater than zero.');
        }

        try {
            $currency = Currency::of($sourceCode);
        } catch (UnknownCurrencyException $exception) {
            throw new \InvalidArgumentException(\sprintf('No supported fraction digit metadata for source currency "%s".', $sourceCode), previous: $exception);
        }

        if ($decimal->getScale() > $currency->getDefaultFractionDigits()) {
            throw new \InvalidArgumentException(\sprintf('The amount must have at most %d fraction digits for %s.', $currency->getDefaultFractionDigits(), $sourceCode));
        }

        return Money::of($decimal, $currency);
    }
}
