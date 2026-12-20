<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use App\ReadModel\ExchangeRateQuote;
use App\Repository\ExchangeRateRepository;
use Psr\Clock\ClockInterface;

final readonly class ExchangeRateHistory
{
    public function __construct(private ExchangeRateRepository $repository, private ClockInterface $clock)
    {
    }

    /**
     * Returns quotes published within the selected period, in ascending publication order.
     *
     * @return list<ExchangeRateQuote>
     */
    public function forPair(string $sourceCode, string $targetCode, string $period): array
    {
        $days = match ($period) {
            '7' => 7,
            '30' => 30,
            '90' => 90,
            'all' => null,
            default => throw new \InvalidArgumentException('Unsupported history period.'),
        };

        $now = $this->clock->now();
        $from = null === $days ? null : $now->sub(new \DateInterval('P'.$days.'D'));

        return $this->repository->findHistory($sourceCode, $targetCode, $from, $now);
    }
}
