<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ExchangeRate;
use App\ReadModel\ExchangeRateQuote;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

final readonly class ExchangeRateRepository
{
    private const string LATEST_OBSERVATION_SQL = <<<'SQL'
        LATERAL (
            SELECT first_to_second, second_to_first, published_at, retrieved_at
            FROM exchange_rate
            WHERE currency_pair_id = p.id
            ORDER BY published_at DESC
            LIMIT 1
        )
        SQL;

    private const string LATEST_QUOTES_SQL = <<<'SQL'
        SELECT CASE WHEN p.first_currency_code = :source THEN p.second_currency_code ELSE p.first_currency_code END AS target_code,
               CAST(CASE WHEN p.first_currency_code = :source THEN r.first_to_second ELSE r.second_to_first END AS text) AS rate,
               r.published_at AT TIME ZONE 'UTC' AS published_at,
               r.retrieved_at AT TIME ZONE 'UTC' AS retrieved_at
        FROM currency_pair p
        JOIN
        SQL.' '.self::LATEST_OBSERVATION_SQL.' r ON true';

    public function __construct(private Connection $connection)
    {
    }

    public function insert(ExchangeRate $rate): void
    {
        $this->connection->insert('exchange_rate', [
            'currency_pair_id' => $rate->pair->getId() ?? throw new \LogicException('Persist the currency pair before inserting exchange rates.'),
            'first_to_second' => $rate->firstToSecond,
            'second_to_first' => $rate->secondToFirst,
            'published_at' => $rate->publishedAt->format('Y-m-d H:i:s.uP'),
            'retrieved_at' => $rate->retrievedAt->format('Y-m-d H:i:s.uP'),
        ]);
    }

    /**
     * Returns the newest published quote for each available target, ordered by target code.
     *
     * @return list<ExchangeRateQuote>
     */
    public function findLatestForSource(string $sourceCode): array
    {
        return $this->fetchQuotes(self::LATEST_QUOTES_SQL."\n".<<<'SQL'
            WHERE p.first_currency_code = :source OR p.second_currency_code = :source
            ORDER BY target_code
            SQL, $sourceCode);
    }

    public function findLatestForPair(string $sourceCode, string $targetCode): ?ExchangeRateQuote
    {
        [$firstCode, $secondCode] = self::orderPair($sourceCode, $targetCode);

        return $this->fetchQuotes(self::LATEST_QUOTES_SQL."\n".<<<'SQL'
            WHERE p.first_currency_code = :first AND p.second_currency_code = :second
            SQL, $sourceCode, ['first' => $firstCode, 'second' => $secondCode])[0] ?? null;
    }

    public function currenciesQuery(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('code', 'name')
            ->from('currency')
            ->orderBy('code');
    }

    /**
     * Limit the pairs before looking up each pair's latest observation.
     *
     * @return list<array<string, mixed>>
     */
    public function findLatestPairPage(string $search, int $offset, int $limit): array
    {
        $pairs = $this->pairsQuery($search)
            ->select('p.id', 'p.first_currency_code', 'p.second_currency_code')
            ->orderBy('p.first_currency_code')
            ->addOrderBy('p.second_currency_code')
            ->setFirstResult($offset)
            ->setMaxResults($limit);

        return $this->connection->createQueryBuilder()
            ->with('pair_page', $pairs)
            ->select('p.first_currency_code', 'p.second_currency_code', 'r.first_to_second', 'r.second_to_first', 'r.published_at', 'r.retrieved_at')
            ->from('pair_page', 'p')
            ->leftJoin('p', self::LATEST_OBSERVATION_SQL, 'r', 'true')
            ->orderBy('p.first_currency_code')
            ->addOrderBy('p.second_currency_code')
            ->setParameters($pairs->getParameters(), $pairs->getParameterTypes())
            ->executeQuery()
            ->fetchAllAssociative();
    }

    public function countPairs(string $search): int
    {
        $count = $this->pairsQuery($search)->select('COUNT(*)')->fetchOne();
        if (!is_numeric($count)) {
            throw new \UnexpectedValueException('Expected a currency pair count.');
        }

        return (int) $count;
    }

    private function pairsQuery(string $search): QueryBuilder
    {
        $query = $this->connection->createQueryBuilder()->from('currency_pair', 'p');
        $search = strtoupper(trim($search));
        if ('' === $search) {
            return $query;
        }

        if (1 !== preg_match('/\A([A-Z]{1,3})(?:[\s\/-]+([A-Z]{1,3}))?\z/', $search, $matches)) {
            return $query->where('FALSE');
        }

        $query->setParameter('first', $matches[1].'%');
        if (!isset($matches[2])) {
            return $query->where('p.first_currency_code LIKE :first OR p.second_currency_code LIKE :first');
        }

        return $query->where(<<<'SQL'
            (p.first_currency_code LIKE :first AND p.second_currency_code LIKE :second)
            OR (p.first_currency_code LIKE :second AND p.second_currency_code LIKE :first)
            SQL)
            ->setParameter('second', $matches[2].'%');
    }

    /**
     * Returns quotes in ascending publication order, including both endpoints of the range.
     * A null start includes all earlier publications.
     *
     * @return list<ExchangeRateQuote>
     */
    public function findHistory(string $sourceCode, string $targetCode, ?\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        [$firstCode, $secondCode] = self::orderPair($sourceCode, $targetCode);

        return $this->fetchQuotes(<<<'SQL'
            SELECT CAST(:target AS text) AS target_code,
                   CAST(CASE WHEN p.first_currency_code = :source THEN r.first_to_second ELSE r.second_to_first END AS text) AS rate,
                   r.published_at AT TIME ZONE 'UTC' AS published_at,
                   r.retrieved_at AT TIME ZONE 'UTC' AS retrieved_at
            FROM currency_pair p
            JOIN exchange_rate r ON r.currency_pair_id = p.id
            WHERE p.first_currency_code = :first AND p.second_currency_code = :second
              AND r.published_at BETWEEN :from AND :to
            ORDER BY r.published_at ASC
            SQL, $sourceCode, [
            'target' => $targetCode,
            'first' => $firstCode,
            'second' => $secondCode,
            'from' => $from?->format('Y-m-d H:i:s.uP') ?? '-infinity',
            'to' => $to->format('Y-m-d H:i:s.uP'),
        ]);
    }

    /**
     * @return array{string, string}
     */
    private static function orderPair(string $sourceCode, string $targetCode): array
    {
        return strcmp($sourceCode, $targetCode) < 0 ? [$sourceCode, $targetCode] : [$targetCode, $sourceCode];
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return list<ExchangeRateQuote>
     */
    private function fetchQuotes(string $sql, string $sourceCode, array $parameters = []): array
    {
        /** @var list<array{target_code: string, rate: string, published_at: string, retrieved_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql, ['source' => $sourceCode, ...$parameters]);
        $utc = new \DateTimeZone('UTC');

        return array_map(static fn (array $row): ExchangeRateQuote => new ExchangeRateQuote(
            $sourceCode,
            $row['target_code'],
            $row['rate'],
            new \DateTimeImmutable($row['published_at'], $utc),
            new \DateTimeImmutable($row['retrieved_at'], $utc),
        ), $rows);
    }
}
