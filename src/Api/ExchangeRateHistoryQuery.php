<?php

declare(strict_types=1);

namespace App\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
final readonly class ExchangeRateHistoryQuery
{
    public function __construct(
        #[Assert\Choice(choices: ['7', '30', '90'])]
        public string $days = '30',
    ) {
    }
}
