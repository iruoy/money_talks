<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ExchangeRate;
use App\ReadModel\ExchangeRateQuote;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * @phpstan-type CurrencyRow array{code: string, name: string}
 * @phpstan-type LatestPairRow array{
 *     first_code: string,
 *     second_code: string,
 *     first_to_second: ?string,
 *     second_to_first: ?string,
 *     published_at: ?string,
 *     retrieved_at: ?string
 * }
 * @phpstan-type LatestPair array{
 *     firstCode: string,
 *     secondCode: string,
 *     forward: ?string,
 *     reverse: ?string,
 *     publishedAt: ?\DateTimeImmutable,
 *     retrievedAt: ?\DateTimeImmutable
 * }
 */
final readonly class ExchangeRateRepository
{
    private const string LATEST_OBSERVATION_SQL = <<<'SQL'
        LATERAL (
            SELECT first_to_second, second_to_first, published_at, retrieved_at
            FROM exchange_rate
            WHERE currency_pair_id = p.id
            ORDER BY published_at DESC
            LIMIT 1
        ) r ON true
        SQL;

    private const string LATEST_QUOTES_SQL = <<<'SQL'
        SELECT CASE WHEN p.first_currency_code = :source THEN p.second_currency_code ELSE p.first_currency_code END AS target_code,
               CAST(CASE WHEN p.first_currency_code = :source THEN r.first_to_second ELSE r.second_to_first END AS text) AS rate,
               r.published_at AT TIME ZONE 'UTC' AS published_at,
               r.retrieved_at AT TIME ZONE 'UTC' AS retrieved_at
        FROM currency_pair p
        JOIN
        SQL.' '.self::LATEST_OBSERVATION_SQL;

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

    /** @return list<CurrencyRow> */
    public function findCurrencyPage(int $limit, int $offset): array
    {
        /** @var list<CurrencyRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT code, name FROM currency ORDER BY code LIMIT :limit OFFSET :offset',
            ['limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return $rows;
    }

    /**
     * Includes stored pairs without any quotes. The two quotes come from the same observation.
     *
     * @return list<LatestPair>
     */
    public function findLatestPairPage(string $search, int $limit, int $offset): array
    {
        $params = ['limit' => $limit, 'offset' => $offset];
        $search = strtoupper(trim($search));
        $filter = '';
        if ('' !== $search) {
            if (1 !== preg_match('/\A([A-Z]{1,3})(?:[\s\/-]+([A-Z]{1,3}))?\z/', $search, $matches)) {
                return [];
            }

            $params['first'] = $matches[1].'%';
            $filter = 'WHERE (first_currency_code LIKE :first OR second_currency_code LIKE :first)';
            if (isset($matches[2])) {
                $params['second'] = $matches[2].'%';
                $filter = <<<'SQL'
                    WHERE (first_currency_code LIKE :first AND second_currency_code LIKE :second)
                       OR (first_currency_code LIKE :second AND second_currency_code LIKE :first)
                    SQL;
            }
        }

        /** @var list<LatestPairRow> $rows */
        $rows = $this->connection->fetchAllAssociative(<<<SQL
            SELECT p.first_currency_code AS first_code, p.second_currency_code AS second_code,
                   CAST(r.first_to_second AS text) AS first_to_second,
                   CAST(r.second_to_first AS text) AS second_to_first,
                   r.published_at AT TIME ZONE 'UTC' AS published_at,
                   r.retrieved_at AT TIME ZONE 'UTC' AS retrieved_at
            FROM (
                SELECT id, first_currency_code, second_currency_code
                FROM currency_pair
                $filter
                ORDER BY first_currency_code, second_currency_code
                LIMIT :limit OFFSET :offset
            ) p
            LEFT JOIN
            SQL.' '.self::LATEST_OBSERVATION_SQL."\nORDER BY first_code, second_code",
            $params,
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        $utc = new \DateTimeZone('UTC');

        return array_map(static fn (array $row): array => [
            'firstCode' => $row['first_code'],
            'secondCode' => $row['second_code'],
            'forward' => $row['first_to_second'],
            'reverse' => $row['second_to_first'],
            'publishedAt' => null === $row['published_at'] ? null : new \DateTimeImmutable($row['published_at'], $utc),
            'retrievedAt' => null === $row['retrieved_at'] ? null : new \DateTimeImmutable($row['retrieved_at'], $utc),
        ], $rows);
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
