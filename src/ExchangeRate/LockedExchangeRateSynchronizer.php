<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use App\Entity\SynchronizationRun;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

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

    public function synchronize(SyncTrigger $trigger): ?SyncResult
    {
        $lock = $this->lockFactory->createLock(self::LOCK_RESOURCE, ttl: null);
        if (!$lock->acquire()) {
            return null;
        }

        try {
            // Commit the attempt before the import opens its own transaction.
            $run = new SynchronizationRun($trigger, $this->clock->now());
            $this->manager->persist($run);
            $this->manager->flush();

            return $this->import($run);
        } finally {
            $lock->release();
        }
    }

    public function synchronizePortal(int $id): void
    {
        $lock = $this->lockFactory->createLock(self::LOCK_RESOURCE, ttl: null);
        try {
            $run = $this->claimPortalRun($id, $lock);
            if (!$run instanceof SynchronizationRun) {
                return;
            }
            if ('failed' === $run->status) {
                throw new PortalSynchronizationFailed(SyncFailure::Busy->value);
            }

            try {
                $result = $this->import($run);
            } catch (\Throwable $exception) {
                throw new PortalSynchronizationFailed(SyncFailure::Unexpected->value, previous: $exception);
            }
            if ($result->failed > 0) {
                throw new PortalSynchronizationFailed($result->failure->value ?? SyncFailure::Unexpected->value);
            }
        } finally {
            if ($lock->isAcquired()) {
                $lock->release();
            }
        }
    }

    private function claimPortalRun(int $id, LockInterface $lock): ?SynchronizationRun
    {
        // Serialize deliveries and never publish "running" before owning the sync lock.
        return $this->manager->wrapInTransaction(function () use ($id, $lock): ?SynchronizationRun {
            $run = $this->manager->find(SynchronizationRun::class, $id, LockMode::PESSIMISTIC_WRITE);
            if (!$run instanceof SynchronizationRun || SyncTrigger::Portal !== $run->trigger) {
                return null;
            }

            if ('queued' !== $run->status) {
                // The previous delivery may have committed the import before it died. Never replay it.
                if ('running' === $run->status && $lock->acquire()) {
                    $run->finish(new SyncResult(0, 0, 1, failure: SyncFailure::Unexpected), $this->clock->now());
                }

                return null;
            }

            if ($lock->acquire()) {
                $run->start($this->clock->now());
            } else {
                $run->finish(new SyncResult(0, 0, 1, failure: SyncFailure::Busy), $this->clock->now());
            }

            return $run;
        });
    }

    private function import(SynchronizationRun $run): SyncResult
    {
        try {
            $result = $this->synchronizer->synchronize();
        } finally {
            $run->finish($result ?? new SyncResult(0, 0, 1, failure: SyncFailure::Unexpected), $this->clock->now());
            $this->manager->flush();
        }

        return $result;
    }
}
