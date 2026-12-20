<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use App\Entity\SynchronizationRun;
use App\Message\SynchronizeExchangeRates;
use App\Repository\SynchronizationRunRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

final readonly class PortalSynchronizationQueue
{
    public function __construct(
        private LockFactory $locks,
        private SynchronizationRunRepository $runs,
        private EntityManagerInterface $manager,
        private ClockInterface $clock,
        private MessageBusInterface $bus,
    ) {
    }

    public function enqueue(): bool
    {
        $submission = $this->locks->createLock('app:exchange-rates:enqueue');
        if (!$submission->acquire()) {
            return false;
        }

        try {
            if ($this->runs->pending() instanceof SynchronizationRun) {
                return false;
            }
            $update = $this->locks->createLock(LockedExchangeRateSynchronizer::LOCK_RESOURCE, ttl: null);
            if (!$update->acquire()) {
                return false;
            }
            $update->release();

            // Commit the queued run and the Doctrine transport message together.
            $this->manager->getConnection()->transactional(function (): void {
                $run = SynchronizationRun::queued($this->clock->now());
                $this->manager->persist($run);
                $this->manager->flush();
                $id = $run->id ?? throw new \LogicException('The queued run has no identifier.');
                $this->bus->dispatch(new SynchronizeExchangeRates($id), [new TransportNamesStamp('async')]);
            });

            return true;
        } finally {
            $submission->release();
        }
    }
}
