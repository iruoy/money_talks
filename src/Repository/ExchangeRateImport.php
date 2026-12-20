<?php

declare(strict_types=1);

namespace App\Repository;

use App\ExchangeRate\FloatRates\FloatRatesHistory;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * @phpstan-type Publication array{
 *     first: string, second: string, published: string,
 *     forward?: string, reverse?: string, inverse_forward?: string, inverse_reverse?: string
 * }
 */
final readonly class ExchangeRateImport
{
    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, string> $currencies   Names keyed by currency code, or the code when only the source is known
     * @param list<Publication>     $publications
     */
    public function store(array $currencies, array $publications, \DateTimeImmutable $retrievedAt): int
    {
        return $this->connection->transactional(function () use ($currencies, $publications, $retrievedAt): int {
            $this->connection->executeStatement(<<<'SQL'
                INSERT INTO currency (code, name)
                SELECT key, value FROM jsonb_each_text(?)
                ON CONFLICT (code) DO UPDATE SET name = excluded.name
                WHERE currency.name = currency.code AND excluded.name <> currency.code
                SQL, [json_encode($currencies, \JSON_THROW_ON_ERROR)]);

            $imported = 0;
            foreach (array_chunk($publications, 1000) as $batch) {
                $json = json_encode($batch, \JSON_THROW_ON_ERROR);
                $this->connection->executeStatement(<<<'SQL'
                    INSERT INTO currency_pair (first_currency_code, second_currency_code)
                    SELECT DISTINCT first, second FROM jsonb_to_recordset(?) AS q(first text, second text)
                    WHERE NOT EXISTS (
                        SELECT FROM currency_pair WHERE first_currency_code = first AND second_currency_code = second
                    )
                    ON CONFLICT (first_currency_code, second_currency_code) DO NOTHING
                    SQL, [$json]);
                $imported += $this->storeBatch($json, $retrievedAt);
            }

            return $imported;
        });
    }

    public function storeHistory(FloatRatesHistory $history, \DateTimeImmutable $retrievedAt): int
    {
        // Historical XML has less precision than daily JSON. Only fill empty UTC days before a newer quote.
        return (int) $this->connection->executeStatement(<<<'SQL'
            INSERT INTO exchange_rate (
                currency_pair_id, published_at, retrieved_at, first_to_second, second_to_first, first_direct, second_direct
            )
            SELECT p.id, :published, :retrieved,
                   CASE WHEN p.first_currency_code = :source THEN q.rate ELSE q.inverse END,
                   CASE WHEN p.first_currency_code = :source THEN q.inverse ELSE q.rate END,
                   p.first_currency_code = :source, p.second_currency_code = :source
            FROM jsonb_to_recordset(:quotes) AS q(target text, rate numeric, inverse numeric)
            JOIN currency_pair p ON p.first_currency_code = LEAST(:source, q.target COLLATE "C")
                                AND p.second_currency_code = GREATEST(:source, q.target COLLATE "C")
            WHERE EXISTS (
                SELECT FROM exchange_rate WHERE currency_pair_id = p.id AND published_at >= :tomorrow
            ) AND NOT EXISTS (
                SELECT FROM exchange_rate WHERE currency_pair_id = p.id AND published_at >= :published AND published_at < :tomorrow
            )
            ON CONFLICT DO NOTHING
            SQL, [
            'quotes' => json_encode($history->quotes, \JSON_THROW_ON_ERROR),
            'source' => $history->source,
            'published' => $history->publishedAt->format('c'),
            'tomorrow' => $history->publishedAt->modify('+1 day')->format('c'),
            'retrieved' => $retrievedAt->format('Y-m-d H:i:s.uP'),
        ]);
    }

    private function storeBatch(string $json, \DateTimeImmutable $retrievedAt): int
    {
        // The final SELECT sees the rates before the upsert, so it can also flag conflicts across retries.
        $rows = $this->connection->iterateAssociative(<<<'SQL'
            WITH incoming AS (
                SELECT p.id AS currency_pair_id, q.*, published AS published_at,
                       coalesce(forward, inverse_forward) AS first_quote,
                       coalesce(reverse, inverse_reverse) AS second_quote
                FROM jsonb_to_recordset(?) AS q(
                    first text, second text, published timestamptz,
                    forward numeric, reverse numeric, inverse_forward numeric, inverse_reverse numeric
                )
                JOIN currency_pair p ON p.first_currency_code = first AND p.second_currency_code = second
            ), written AS (
                INSERT INTO exchange_rate AS r (
                    currency_pair_id, published_at, retrieved_at, first_to_second, second_to_first, first_direct, second_direct
                )
                SELECT currency_pair_id, published_at, ?, first_quote, second_quote, forward IS NOT NULL, reverse IS NOT NULL
                FROM incoming
                ON CONFLICT (currency_pair_id, published_at) DO UPDATE SET
                    first_to_second = CASE WHEN r.first_direct THEN r.first_to_second ELSE excluded.first_to_second END,
                    second_to_first = CASE WHEN r.second_direct THEN r.second_to_first ELSE excluded.second_to_first END,
                    first_direct = TRUE, second_direct = TRUE, retrieved_at = excluded.retrieved_at
                WHERE (NOT r.first_direct AND excluded.first_direct) OR (NOT r.second_direct AND excluded.second_direct)
                RETURNING currency_pair_id, published_at
            )
            SELECT first, second, published, w.currency_pair_id IS NOT NULL AS imported,
                   forward <> inverse_forward OR reverse <> inverse_reverse
                   OR first_quote <> r.first_to_second OR second_quote <> r.second_to_first AS conflict
            FROM incoming
            LEFT JOIN written w USING (currency_pair_id, published_at)
            LEFT JOIN exchange_rate r USING (currency_pair_id, published_at)
            SQL, [$json, $retrievedAt->format('Y-m-d H:i:s.uP')]);

        $imported = 0;
        foreach ($rows as $row) {
            if (true === $row['imported']) {
                ++$imported;
            }
            if (true === $row['conflict']) {
                $this->logger->warning('Conflicting FloatRates quotes for {first}/{second} at {published}.', $row);
            }
        }

        return $imported;
    }
}
