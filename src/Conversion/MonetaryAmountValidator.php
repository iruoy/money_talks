<?php

declare(strict_types=1);

namespace App\Conversion;

use Brick\Math\BigDecimal;
use Brick\Money\Currency;
use Brick\Money\Exception\UnknownCurrencyException;
use Brick\Money\Money;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class MonetaryAmountValidator
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * @throws \InvalidArgumentException if the amount is invalid or the source currency metadata is unsupported
     */
    public function validate(string $amount, string $sourceCode): Money
    {
        if (1 !== preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $amount)) {
            throw new \InvalidArgumentException($this->translator->trans('The amount must be a positive number. Use a period as the decimal separator.'));
        }

        $decimal = BigDecimal::of($amount);

        if ($decimal->isZero()) {
            throw new \InvalidArgumentException($this->translator->trans('The amount must be greater than zero.'));
        }

        try {
            $currency = Currency::of($sourceCode);
        } catch (UnknownCurrencyException $exception) {
            $message = $this->translator->trans('No supported fraction digit metadata for source currency "%currency%".', ['%currency%' => $sourceCode]);

            throw new \InvalidArgumentException($message, previous: $exception);
        }

        if ($decimal->getScale() > $currency->getDefaultFractionDigits()) {
            $message = $this->translator->trans('The amount must have at most %digits% fraction digits for %currency%.', [
                '%digits%' => $currency->getDefaultFractionDigits(),
                '%currency%' => $sourceCode,
            ]);

            throw new \InvalidArgumentException($message);
        }

        return Money::of($decimal, $currency);
    }
}
