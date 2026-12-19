<?php

declare(strict_types=1);

namespace App\Tests\ExchangeRate;

use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\ExchangeRate;
use App\ExchangeRate\ExchangeRateHistory;
use App\Repository\ExchangeRateRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class ExchangeRateHistoryTest extends KernelTestCase
{
    private Connection $connection;
    private ExchangeRateHistory $history;

    protected function setUp(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $this->connection->beginTransaction();
        $repository = new ExchangeRateRepository($this->connection);
        $this->history = new ExchangeRateHistory($repository, new MockClock('2026-12-19 12:00:00 UTC'));

        $eur = new Currency('EUR', 'Euro');
        $usd = new Currency('USD', 'US Dollar');
        $pair = new CurrencyPair($eur, $usd);
        foreach ([$eur, $usd, $pair] as $entity) {
            $manager->persist($entity);
        }
        $manager->flush();

        foreach ([
            ['2026-12-20 12:00:00 UTC', '9', '9'],
            ['2026-12-19 12:00:00 UTC', '1.123456789012345678900', '0.987654321098765432100'],
            ['2026-12-12 12:00:00 UTC', '2', '0.5'],
            ['2026-11-19 12:00:00 UTC', '3', '0.3'],
            ['2026-09-20 12:00:00 UTC', '4', '0.2'],
            ['1900-01-01 00:00:00 UTC', '5', '0.1'],
        ] as [$date, $forward, $reverse]) {
            $published = new \DateTimeImmutable($date);
            $repository->insert(new ExchangeRate($pair, $forward, $reverse, $published, $published));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    public function testPeriodsAndDirections(): void
    {
        $this->assertSame(['2', '1.123456789012345678900'], array_column($this->history->forPair('EUR', 'USD', '7'), 'rate'));
        $this->assertSame(['3', '2', '1.123456789012345678900'], array_column($this->history->forPair('EUR', 'USD', '30'), 'rate'));
        $this->assertSame(['4', '3', '2', '1.123456789012345678900'], array_column($this->history->forPair('EUR', 'USD', '90'), 'rate'));
        $all = $this->history->forPair('USD', 'EUR', 'all');
        $this->assertSame(['0.1', '0.2', '0.3', '0.5', '0.987654321098765432100'], array_column($all, 'rate'));
        $this->assertSame('1900-01-01', $all[0]->publishedAt->format('Y-m-d'));
        $this->assertSame([], $this->history->forPair('EUR', 'JPY', 'all'));
    }

    public function testInvalidPeriodIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->history->forPair('EUR', 'USD', '365');
    }
}
