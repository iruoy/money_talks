<?php

declare(strict_types=1);

namespace App\Tests\Conversion;

use App\Conversion\MonetaryAmountValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

final class MonetaryAmountValidatorTest extends TestCase
{
    private MonetaryAmountValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new MonetaryAmountValidator(new IdentityTranslator());
    }

    #[DataProvider('validAmounts')]
    public function testValidatesAmounts(string $amount, string $sourceCode, string $expectedAmount): void
    {
        $money = $this->validator->validate($amount, $sourceCode);

        $this->assertSame($sourceCode, $money->getCurrency()->getCurrencyCode());
        $this->assertSame($expectedAmount, (string) $money->getAmount());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function validAmounts(): iterable
    {
        yield 'two fraction digits' => ['0.01', 'USD', '0.01'];
        yield 'padded to source scale' => ['0012.5', 'USD', '12.50'];
        yield 'zero fraction digits' => ['12', 'JPY', '12'];
        yield 'three fraction digits' => ['0.001', 'KWD', '0.001'];
        yield 'beyond native numeric precision' => ['123456789012345678901234567890.12', 'USD', '123456789012345678901234567890.12'];
    }

    #[DataProvider('invalidAmounts')]
    public function testRejectsInvalidAmounts(string $amount): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->validator->validate($amount, 'USD');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidAmounts(): iterable
    {
        yield 'empty' => [''];
        yield 'negative' => ['-0.01'];
        yield 'integer zero' => ['0'];
        yield 'decimal zero' => ['00.00'];
        yield 'exponent' => ['1e2'];
        yield 'fraction notation' => ['1/2'];
        yield 'comma' => ['1,20'];
        yield 'trailing newline' => ["1.20\n"];
        yield 'unrecognized number' => ['NaN'];
    }

    #[DataProvider('excessPrecisionAmounts')]
    public function testRejectsExcessSourcePrecision(string $amount, string $sourceCode, int $fractionDigits): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIs(\sprintf('The amount must have at most %d fraction digits for %s.', $fractionDigits, $sourceCode));

        $this->validator->validate($amount, $sourceCode);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function excessPrecisionAmounts(): iterable
    {
        yield 'two fraction digits' => ['1.234', 'USD', 2];
        yield 'trailing zero counts' => ['1.230', 'USD', 2];
        yield 'zero fraction digits' => ['1.0', 'JPY', 0];
        yield 'three fraction digits' => ['1.2345', 'KWD', 3];
    }

    #[DataProvider('unsupportedCurrencies')]
    public function testRejectsUnsupportedCurrencyMetadata(string $sourceCode): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIs(\sprintf('No supported fraction digit metadata for source currency "%s".', $sourceCode));

        $this->validator->validate('1', $sourceCode);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedCurrencies(): iterable
    {
        yield 'unknown code' => ['ZZZ'];
        yield 'ISO code without minor units' => ['XAU'];
    }
}
