<?php

declare(strict_types=1);

namespace App\ReadModel;

use Doctrine\DBAL\Connection;

final readonly class AdminDashboardCounts
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return array{users: int, allowedIps: int, currencies: int, currencyPairs: int} */
    public function fetch(): array
    {
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT (SELECT COUNT(*) FROM "user") AS users,
                   (SELECT COUNT(*) FROM allowed_ip) AS allowed_ips,
                   (SELECT COUNT(*) FROM currency) AS currencies,
                   (SELECT COUNT(*) FROM currency_pair) AS currency_pairs
            SQL);
        if (false === $row) {
            throw new \UnexpectedValueException('The dashboard count query returned no row.');
        }

        return [
            'users' => self::parseCount($row['users']),
            'allowedIps' => self::parseCount($row['allowed_ips']),
            'currencies' => self::parseCount($row['currencies']),
            'currencyPairs' => self::parseCount($row['currency_pairs']),
        ];
    }

    private static function parseCount(mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }
        if (\is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new \UnexpectedValueException('The dashboard count query returned a non-integer count.');
    }
}
