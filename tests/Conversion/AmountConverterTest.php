<?php

declare(strict_types=1);

namespace App\Tests\Conversion;

use App\Conversion\AmountConverter;
use App\Conversion\ExchangeRateProvider;
use App\Conversion\MonetaryAmountValidator;
use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\ExchangeRate;
use App\Repository\ExchangeRateRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AmountConverterTest extends KernelTestCase
{
    private Connection $connection;
    private AmountConverter $converter;

    protected function setUp(): void
    {
        self::bootKernel(['debug' => true]);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $this->connection->beginTransaction();
        $repository = new ExchangeRateRepository($this->connection);
        $this->converter = new AmountConverter(new MonetaryAmountValidator(), new ExchangeRateProvider($repository));

        $eur = new Currency('EUR', 'Euro');
        $manager->persist($eur);
        $pairs = [];
        foreach (['GBP', 'JPY', 'KWD', 'QQQ', 'USD'] as $code) {
            $target = new Currency($code, $code);
            $manager->persist($target);
            $pairs[$code] = new CurrencyPair($eur, $target);
            $manager->persist($pairs[$code]);
        }

        $manager->flush();

        $published = new \DateTimeImmutable('2026-12-18 00:00:00.123456Z');
        $earlier = $published->modify('-1 day');
        $retrieved = new \DateTimeImmutable('2026-12-18 01:00:00Z');
        $repository->insert(new ExchangeRate($pairs['JPY'], '150.25', '0.0066', $earlier, $retrieved));
        $repository->insert(new ExchangeRate($pairs['KWD'], '0.33375', '3', $published, $retrieved));
        $repository->insert(new ExchangeRate($pairs['QQQ'], '1', '1', $published, $retrieved));
        $repository->insert(new ExchangeRate($pairs['USD'], '1.002500000000000000001', '0.9975', $published, $retrieved));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testOneSnapshotConvertsAllSupportedTargetsAndRoundsOnlyTheFinalAmounts(): void
    {
        $queryLog = self::getContainer()->get('doctrine.debug_data_holder');
        $queryLog->reset();

        $results = $this->converter->convert('2.00', 'EUR');

        $this->assertCount(1, $queryLog->getData()['default']);
        $this->assertSame(['JPY', 'KWD', 'USD'], array_keys($results));
        $this->assertSame('JPY 300', (string) $results['JPY']->amount);
        $this->assertSame('KWD 0.668', (string) $results['KWD']->amount);
        $this->assertSame('USD 2.01', (string) $results['USD']->amount);
        $this->assertSame('1.002500000000000000001', $results['USD']->quote->rate);
        $this->assertSame('2026-12-18 00:00:00.123456 UTC', $results['USD']->quote->publishedAt->format('Y-m-d H:i:s.u e'));
        $this->assertSame('2026-12-17', $results['JPY']->quote->publishedAt->format('Y-m-d'));
        $this->assertSame('2026-12-18 01:00:00 UTC', $results['JPY']->quote->retrievedAt->format('Y-m-d H:i:s e'));
    }

    public function testReverseConversionUsesThePublishedReverseRate(): void
    {
        $results = $this->converter->convert('10000.00', 'USD');

        $this->assertSame(['EUR'], array_keys($results));
        $this->assertSame('EUR 9975.00', (string) $results['EUR']->amount);
        $this->assertSame('0.9975', $results['EUR']->quote->rate);
    }

    #[DataProvider('centBoundaries')]
    public function testConversionRoundsAtHalfEvenCentBoundaries(string $amount, string $expected): void
    {
        $results = $this->converter->convert($amount, 'USD');

        $this->assertSame($expected, (string) $results['EUR']->amount);
    }

    /** @return iterable<string, array{string, string}> */
    public static function centBoundaries(): iterable
    {
        yield '5.975025 is above 5.975' => ['5.99', 'EUR 5.98'];
        yield '5.985 ties toward the lower even cent' => ['6.00', 'EUR 5.98'];
        yield '5.994975 is below 5.995' => ['6.01', 'EUR 5.99'];
        yield '1.995 ties toward the higher even cent' => ['2.00', 'EUR 2.00'];
    }

    public function testMissingRatesGiveNoConversions(): void
    {
        $this->assertSame([], $this->converter->convert('1', 'GBP'));
    }

    public function testInvalidSourcePrecisionIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->converter->convert('1.1', 'JPY');
    }
}
