<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use App\Entity\SynchronizationRun;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

final readonly class LockedExchangeRateSynchronizer
{
    public const string LOCK_RESOURCE = 'app:exchange-rates:update';

    public function __construct(
        private ExchangeRateSynchronizer $synchronizer,
        private LockFactory $lockFactory,
        private EntityManagerInterface $manager,
        private ClockInterface $clock,
    ) {
    }

    public function synchronize(SyncTrigger $trigger, ?SynchronizationRun $run = null): ?SyncResult
    {
        $lock = $this->lockFactory->createLock(self::LOCK_RESOURCE, ttl: null);
        if (!$lock->acquire()) {
            if ($run instanceof SynchronizationRun) {
                $run->finish(new SyncResult(0, 0, 1, failure: SyncFailure::Busy), $this->clock->now());
                $this->manager->flush();
            }

            return null;
        }

        try {
            if (!$run instanceof SynchronizationRun) {
                // Commit the attempt before the import opens its own transaction.
                $run = new SynchronizationRun($trigger, $this->clock->now());
                $this->manager->persist($run);
                $this->manager->flush();
            }

            try {
                $result = $this->synchronizer->synchronize();
            } finally {
                $run->finish($result ?? new SyncResult(0, 0, 1, failure: SyncFailure::Unexpected), $this->clock->now());
                $this->manager->flush();
            }

            return $result;
        } finally {
            $lock->release();
        }
    }
}
