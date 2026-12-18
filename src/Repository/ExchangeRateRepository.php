<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ExchangeRate;
use Doctrine\DBAL\Connection;

final readonly class ExchangeRateRepository
{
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
}
