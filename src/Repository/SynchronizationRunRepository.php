<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SynchronizationRun;
use App\ExchangeRate\SyncTrigger;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SynchronizationRun> */
final class SynchronizationRunRepository extends ServiceEntityRepository
{
    private const array NEWEST_FIRST = ['startedAt' => 'DESC', 'id' => 'DESC'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SynchronizationRun::class);
    }

    public function latestAttempt(): ?SynchronizationRun
    {
        return $this->findOneBy([], self::NEWEST_FIRST);
    }

    public function lastSuccessful(): ?SynchronizationRun
    {
        return $this->findOneBy(['status' => 'successful'], self::NEWEST_FIRST);
    }

    public function pending(): ?SynchronizationRun
    {
        return $this->findOneBy(['status' => ['queued', 'running']], self::NEWEST_FIRST);
    }

    public function claimPortalRun(int $id, \DateTimeImmutable $now): ?SynchronizationRun
    {
        // A redelivery must not import again, even if the first worker has already released the sync lock.
        return $this->getEntityManager()->wrapInTransaction(function () use ($id, $now): ?SynchronizationRun {
            $run = $this->find($id, LockMode::PESSIMISTIC_WRITE);
            if (!$run instanceof SynchronizationRun || SyncTrigger::Portal !== $run->trigger || 'queued' !== $run->status) {
                return null;
            }

            $run->start($now);

            return $run;
        });
    }

    /** @return list<SynchronizationRun> */
    public function recent(int $offset, int $limit): array
    {
        return $this->findBy([], self::NEWEST_FIRST, $limit, $offset);
    }
}
