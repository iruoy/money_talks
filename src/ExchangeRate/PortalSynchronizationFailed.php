<?php

declare(strict_types=1);

namespace App\ExchangeRate;

/** The portal claim committed. Messenger must not retry the import. */
final class PortalSynchronizationFailed extends \RuntimeException
{
}
