<?php

declare(strict_types=1);

namespace App\ExchangeRate;

enum SyncFailure: string
{
    case Busy = 'Another synchronization is already running. Try again later.';
    case Discovery = 'Could not discover the available feeds.';
    case Feed = 'Some feeds could not be downloaded or contained invalid data.';
    case Storage = 'Could not store the observations.';
    case Unexpected = 'Synchronization stopped unexpectedly.';
}
