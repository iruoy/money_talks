<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\ExchangeRate;
use App\Repository\ExchangeRateRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ExchangeRatePersistenceTest extends KernelTestCase
{
    private Connection $connection;
    private ExchangeRateRepository $repository;
    private CurrencyPair $pair;

    protected function setUp(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $this->connection->beginTransaction();
        $this->repository = new ExchangeRateRepository($this->connection);

        $usd = new Currency('USD', 'US Dollar');
        $eur = new Currency('EUR', 'Euro');
        $this->pair = new CurrencyPair($usd, $eur);
        $manager->persist($usd);
        $manager->persist($eur);
        $manager->persist($this->pair);
        $manager->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testBothQuotesAndInstantsSurviveStorageWithoutRounding(): void
    {
        $this->connection->executeStatement("SET LOCAL TIME ZONE 'America/New_York'");
        $rate = new ExchangeRate(
            $this->pair,
            '1.123456789012345678901234567890',
            '0.890123456789012345678901234567',
            new \DateTimeImmutable('2026-12-18 00:01:00.123456+05:30'),
            new \DateTimeImmutable('2026-12-17 15:32:00.987654-03:00'),
        );
        $this->repository->insert($rate);

        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT first_currency_code, second_currency_code, first_to_second, second_to_first,
                   published_at AT TIME ZONE 'UTC' AS published, retrieved_at AT TIME ZONE 'UTC' AS retrieved
            FROM exchange_rate JOIN currency_pair ON currency_pair_id = id
            WHERE currency_pair_id = ?
            SQL, [$this->pair->getId()]);

        $this->assertSame([
            'first_currency_code' => 'EUR',
            'second_currency_code' => 'USD',
            'first_to_second' => $rate->firstToSecond,
            'second_to_first' => $rate->secondToFirst,
            'published' => '2026-12-17 18:31:00.123456',
            'retrieved' => '2026-12-17 18:32:00.987654',
        ], $row);
    }

    public function testDuplicatePublicationDoesNotChangeHistory(): void
    {
        $instant = new \DateTimeImmutable('2026-12-18 10:00:00+00:00');
        $gbp = new Currency('GBP', 'Pound Sterling');
        $eurGbp = new CurrencyPair($this->pair->getFirstCurrency(), $gbp);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($gbp);
        $manager->persist($eurGbp);
        $manager->flush();

        $this->repository->insert(new ExchangeRate($this->pair, '2', '0.5', $instant, $instant));
        $this->repository->insert(new ExchangeRate($eurGbp, '0.9', '1.1', $instant, $instant));
        $this->repository->insert(new ExchangeRate($this->pair, '3', '0.33', $instant->modify('+1 microsecond'), $instant->modify('+1 minute')));

        try {
            $this->connection->transactional(function () use ($instant): void {
                $this->repository->insert(new ExchangeRate($this->pair, '4', '0.25', new \DateTimeImmutable('2026-12-18 11:00:00+01:00'), $instant->modify('+2 minutes')));
            });
            self::fail('The database accepted a duplicate publication.');
        } catch (UniqueConstraintViolationException $exception) {
            $this->assertSame('23505', $exception->getSQLState());
        }

        $this->assertSame([
            ['GBP', '0.9', '1.1', '2026-12-18 10:00:00', '2026-12-18 10:00:00'],
            ['USD', '2', '0.5', '2026-12-18 10:00:00', '2026-12-18 10:00:00'],
            ['USD', '3', '0.33', '2026-12-18 10:00:00.000001', '2026-12-18 10:01:00'],
        ], $this->connection->fetchAllNumeric(<<<'SQL'
            SELECT second_currency_code, first_to_second, second_to_first,
                   published_at AT TIME ZONE 'UTC', retrieved_at AT TIME ZONE 'UTC'
            FROM exchange_rate JOIN currency_pair ON currency_pair_id = id
            WHERE currency_pair_id IN (?, ?)
            ORDER BY published_at, second_currency_code
            SQL, [$this->pair->getId(), $eurGbp->getId()]));
    }

    #[DataProvider('invalidQuotes')]
    public function testRejectsInvalidQuotes(string $forward, string $reverse): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ExchangeRate($this->pair, $forward, $reverse, new \DateTimeImmutable(), new \DateTimeImmutable());
    }

    #[DataProvider('invalidQuotes')]
    public function testDatabaseRejectsInvalidQuotes(string $forward, string $reverse): void
    {
        try {
            $this->connection->insert('exchange_rate', [
                'currency_pair_id' => $this->pair->getId(),
                'first_to_second' => $forward,
                'second_to_first' => $reverse,
                'published_at' => '2026-12-18 00:00:00Z',
                'retrieved_at' => '2026-12-18 00:01:00Z',
            ]);
        } catch (DriverException $exception) {
            $this->assertContains($exception->getSQLState(), ['23514', '22P02']);

            return;
        }

        self::fail('The database accepted an invalid quote.');
    }

    /** @return iterable<array{string, string}> */
    public static function invalidQuotes(): iterable
    {
        foreach (['0.000', '-1', 'NaN', 'Infinity', '-Infinity', '1.2.3', ''] as $invalid) {
            yield [$invalid, '1'];
            yield ['1', $invalid];
        }
    }
}
