<?php

declare(strict_types=1);

namespace App\Message;

final readonly class SynchronizeExchangeRates
{
    public function __construct(public ?int $portalRunId = null)
    {
    }
}
