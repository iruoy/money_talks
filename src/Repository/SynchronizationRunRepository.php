<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SynchronizationRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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

    /** @return list<SynchronizationRun> */
    public function recent(int $offset, int $limit): array
    {
        return $this->findBy([], self::NEWEST_FIRST, $limit, $offset);
    }
}
