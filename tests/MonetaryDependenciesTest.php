<?php

declare(strict_types=1);

namespace App\Tests;

use Brick\Math\BigDecimal;
use Brick\Money\Currency;
use Brick\Money\Money;
use PHPUnit\Framework\TestCase;

final class MonetaryDependenciesTest extends TestCase
{
    public function testCurrencyMetadata(): void
    {
        $this->assertSame(2, Currency::of('USD')->getDefaultFractionDigits());
        $this->assertSame(0, Currency::of('JPY')->getDefaultFractionDigits());
        $this->assertSame(3, Currency::of('KWD')->getDefaultFractionDigits());
    }

    public function testDecimalArithmetic(): void
    {
        $this->assertSame('0.3', (string) BigDecimal::of('0.1')->plus('0.2'));
        $this->assertSame('0.30', (string) Money::of('0.10', 'USD')->plus('0.20')->getAmount());
    }
}
