<?php

declare(strict_types=1);

namespace App\Conversion;

use App\Repository\ExchangeRateRepository;

final readonly class ExchangeRateProvider
{
    public function __construct(private ExchangeRateRepository $repository)
    {
    }

    public function forSource(string $sourceCode): ExchangeRateSnapshot
    {
        return new ExchangeRateSnapshot($sourceCode, $this->repository->findLatestForSource($sourceCode));
    }
}
