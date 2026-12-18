<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\ExchangeRate;
use App\ReadModel\ExchangeRateQuote;
use App\Repository\ExchangeRateRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ExchangeRateQueryTest extends KernelTestCase
{
    private Connection $connection;
    private ExchangeRateRepository $repository;
    private CurrencyPair $eurUsd;
    private CurrencyPair $eurAud;
    private CurrencyPair $audUsd;

    protected function setUp(): void
    {
        self::bootKernel(['debug' => true]);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $this->connection->beginTransaction();
        $this->connection->executeStatement("SET LOCAL TIME ZONE 'America/New_York'");
        $this->repository = new ExchangeRateRepository($this->connection);

        $eur = new Currency('EUR', 'Euro');
        $usd = new Currency('USD', 'US Dollar');
        $aud = new Currency('AUD', 'Australian Dollar');
        $jpy = new Currency('JPY', 'Yen');
        $this->eurUsd = new CurrencyPair($eur, $usd);
        $this->eurAud = new CurrencyPair($eur, $aud);
        $this->audUsd = new CurrencyPair($aud, $usd);

        foreach ([$eur, $usd, $aud, $jpy, $this->eurUsd, $this->eurAud, $this->audUsd, new CurrencyPair($eur, $jpy)] as $entity) {
            $manager->persist($entity);
        }

        $manager->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testLatestSelectsEachPairsLatestPublicationInOneQuery(): void
    {
        $this->insert($this->eurUsd, '1.123456789012345678901', '0.89', '2026-12-18 00:01:00.123456+05:30', '2026-12-17 15:32:00.987654-03:00');
        $this->insert($this->eurUsd, '1.2', '0.8', '2026-12-17 18:31:00.123455Z', '2026-12-19 00:00:00Z');
        $this->insert($this->eurAud, '0.61', '1.701234567890123456789', '2026-12-16 00:00:00Z');
        $this->insert($this->audUsd, '0.732', '1.36', '2026-12-19 00:00:00Z');

        $queryLog = self::getContainer()->get('doctrine.debug_data_holder');
        $queryLog->reset();

        $quotes = $this->repository->findLatestForSource('EUR');

        $this->assertCount(1, $queryLog->getData()['default']);
        $this->assertSame(['EUR', 'EUR'], array_column($quotes, 'sourceCode'));
        $this->assertSame(['AUD', 'USD'], array_column($quotes, 'targetCode'));
        $this->assertSame(['1.701234567890123456789', '1.123456789012345678901'], array_column($quotes, 'rate'));
        $this->assertSame('2026-12-16 00:00:00.000000 UTC', $quotes[0]->publishedAt->format('Y-m-d H:i:s.u e'));
        $this->assertSame('2026-12-17 18:31:00.123456 UTC', $quotes[1]->publishedAt->format('Y-m-d H:i:s.u e'));
        $this->assertSame('2026-12-17 18:32:00.987654 UTC', $quotes[1]->retrievedAt->format('Y-m-d H:i:s.u e'));
        $this->assertSame([], $this->repository->findLatestForSource('JPY'));
    }

    public function testHistoryIncludesThePublicationBoundsInBothDirections(): void
    {
        $this->insert($this->eurUsd, '1.17', '0.93', '2026-12-18 00:00:00.123458Z');
        $this->insert($this->eurUsd, '1.1', '0.8', '2026-12-18 00:00:00.123455Z');
        $this->insert($this->eurUsd, '1.2345678901234567890', '0.8999999999999999999', '2026-12-18 00:00:00.123456Z');
        $this->insert($this->eurUsd, '1.23', '0.921', '2026-12-18 00:00:00.123457Z');
        $this->insert($this->eurAud, '0.5', '2', '2026-12-18 00:00:00.123456Z');

        $from = new \DateTimeImmutable('2026-12-18 05:30:00.123456+05:30');
        $to = new \DateTimeImmutable('2026-12-17 21:00:00.123457-03:00');
        $forward = $this->repository->findHistory('EUR', 'USD', $from, $to);
        $reverse = $this->repository->findHistory('USD', 'EUR', $from, $to);

        $this->assertSame(['1.2345678901234567890', '1.23'], array_column($forward, 'rate'));
        $this->assertSame(['0.8999999999999999999', '0.921'], array_column($reverse, 'rate'));
        $this->assertSame(['USD', 'USD'], array_column($reverse, 'sourceCode'));
        $this->assertSame(['EUR', 'EUR'], array_column($reverse, 'targetCode'));
        $this->assertSame(['2026-12-18 00:00:00.123456 UTC', '2026-12-18 00:00:00.123457 UTC'], array_map(
            static fn (ExchangeRateQuote $quote): string => $quote->publishedAt->format('Y-m-d H:i:s.u e'),
            $reverse,
        ));
        $this->assertSame([], $this->repository->findHistory('EUR', 'JPY', $from, $to));
        $this->assertSame([], $this->repository->findHistory('EUR', 'GBP', $from, $to));
    }

    private function insert(CurrencyPair $pair, string $firstToSecond, string $secondToFirst, string $publishedAt, ?string $retrievedAt = null): void
    {
        $this->repository->insert(new ExchangeRate(
            $pair,
            $firstToSecond,
            $secondToFirst,
            new \DateTimeImmutable($publishedAt),
            new \DateTimeImmutable($retrievedAt ?? $publishedAt),
        ));
    }
}
