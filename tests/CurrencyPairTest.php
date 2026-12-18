<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Currency;
use App\Entity\CurrencyPair;
use PHPUnit\Framework\TestCase;

final class CurrencyPairTest extends TestCase
{
    public function testPairUsesAlphabeticalCodeOrderInBothDirections(): void
    {
        $eur = new Currency('EUR', 'Euro');
        $usd = new Currency('USD', 'US Dollar');

        foreach ([new CurrencyPair($eur, $usd), new CurrencyPair($usd, $eur)] as $pair) {
            $this->assertSame($eur, $pair->getFirstCurrency());
            $this->assertSame($usd, $pair->getSecondCurrency());
        }
    }

    public function testPairRejectsTheSameCurrencyCodeOnDifferentObjects(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CurrencyPair(new Currency('USD', 'US Dollar'), new Currency('USD', 'United States Dollar'));
    }

    public function testCurrencyRejectsAnInvalidCode(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Currency('usd', 'US Dollar');
    }
}
