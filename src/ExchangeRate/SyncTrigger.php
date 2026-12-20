<?php

declare(strict_types=1);

namespace App\ExchangeRate;

enum SyncTrigger: string
{
    case Cli = 'cli';
    case Scheduled = 'scheduled';
    case Portal = 'portal';
}
