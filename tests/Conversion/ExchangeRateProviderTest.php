<?php

declare(strict_types=1);

namespace App\Tests\Conversion;

use App\Conversion\ExchangeRateProvider;
use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\ExchangeRate;
use App\Repository\ExchangeRateRepository;
use Brick\Math\BigDecimal;
use Brick\Money\Currency as BrickCurrency;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ExchangeRateProviderTest extends KernelTestCase
{
    private Connection $connection;
    private ExchangeRateProvider $provider;

    protected function setUp(): void
    {
        self::bootKernel(['debug' => true]);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $this->connection->beginTransaction();
        $repository = new ExchangeRateRepository($this->connection);
        $this->provider = new ExchangeRateProvider($repository);

        $eur = new Currency('EUR', 'Euro');
        $usd = new Currency('USD', 'US Dollar');
        $aud = new Currency('AUD', 'Australian Dollar');
        $jpy = new Currency('JPY', 'Yen');
        $kwd = new Currency('KWD', 'Kuwaiti Dinar');
        $eurUsd = new CurrencyPair($eur, $usd);
        $audEur = new CurrencyPair($aud, $eur);
        $audJpy = new CurrencyPair($aud, $jpy);

        foreach ([$eur, $usd, $aud, $jpy, $kwd, $eurUsd, $audEur, $audJpy, new CurrencyPair($eur, $kwd)] as $entity) {
            $manager->persist($entity);
        }

        $manager->flush();

        $earlier = new \DateTimeImmutable('2026-12-17 00:00:00Z');
        $published = new \DateTimeImmutable('2026-12-18 00:00:00.123456Z');
        $retrieved = new \DateTimeImmutable('2026-12-18 00:01:00Z');
        $repository->insert(new ExchangeRate($eurUsd, '1.123456789012345678900', '0.890123456789012345670', $published, $retrieved));
        $repository->insert(new ExchangeRate($eurUsd, '1.2', '0.8', $earlier, $retrieved->modify('+1 day')));
        $repository->insert(new ExchangeRate($audEur, '0.6', '1.7', $earlier, $retrieved));
        $repository->insert(new ExchangeRate($audJpy, '98', '0.01', $earlier, $retrieved));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testOneSnapshotExposesLatestPublishedRatesAndMetadataInBothCanonicalDirections(): void
    {
        $eur = BrickCurrency::of('EUR');
        $usd = BrickCurrency::of('USD');
        $aud = BrickCurrency::of('AUD');
        $queryLog = self::getContainer()->get('doctrine.debug_data_holder');
        $queryLog->reset();

        $snapshot = $this->provider->forSource('EUR');

        $this->assertSame(['AUD', 'USD'], array_keys($snapshot->quotes));
        $this->assertSame('EUR', $snapshot->quotes['USD']->sourceCode);
        $this->assertSame('2026-12-18 00:00:00.123456 UTC', $snapshot->quotes['USD']->publishedAt->format('Y-m-d H:i:s.u e'));
        $this->assertSame('2026-12-18 00:01:00 UTC', $snapshot->quotes['USD']->retrievedAt->format('Y-m-d H:i:s e'));
        $this->assertSame('2026-12-17', $snapshot->quotes['AUD']->publishedAt->format('Y-m-d'));
        $rate = $snapshot->getExchangeRate($eur, $usd);
        $this->assertInstanceOf(BigDecimal::class, $rate);
        $this->assertSame('1.123456789012345678900', (string) $rate);
        $this->assertSame('1.7', (string) $snapshot->getExchangeRate($eur, $aud));
        $this->assertCount(1, $queryLog->getData()['default']);

        $reverse = $this->provider->forSource('USD');
        $this->assertSame('0.890123456789012345670', (string) $reverse->getExchangeRate($usd, $eur));
    }

    public function testUnavailableQuotesAreNotSynthesized(): void
    {
        $eur = BrickCurrency::of('EUR');
        $usd = BrickCurrency::of('USD');
        $kwd = BrickCurrency::of('KWD');
        $snapshot = $this->provider->forSource('EUR');

        $this->assertNull($snapshot->getExchangeRate($eur, $kwd));
        $this->assertNull($snapshot->getExchangeRate($eur, BrickCurrency::of('JPY')));
        $this->assertNull($snapshot->getExchangeRate($eur, $eur));
        $this->assertNull($snapshot->getExchangeRate($usd, BrickCurrency::of('AUD')));
        $this->assertNull($snapshot->getExchangeRate($eur, $usd, ['date' => '2026-12-17']));

        $empty = $this->provider->forSource('KWD');
        $this->assertSame([], $empty->quotes);
        $this->assertNull($empty->getExchangeRate($kwd, $eur));
    }
}
