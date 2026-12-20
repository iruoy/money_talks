<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use Symfony\Component\Lock\LockFactory;

final readonly class LockedExchangeRateSynchronizer
{
    private const string LOCK_RESOURCE = 'app:exchange-rates:update';

    public function __construct(
        private ExchangeRateSynchronizer $synchronizer,
        private LockFactory $lockFactory,
    ) {
    }

    public function synchronize(): ?SyncResult
    {
        $lock = $this->lockFactory->createLock(self::LOCK_RESOURCE, ttl: null);
        if (!$lock->acquire()) {
            return null;
        }

        try {
            return $this->synchronizer->synchronize();
        } finally {
            $lock->release();
        }
    }
}
