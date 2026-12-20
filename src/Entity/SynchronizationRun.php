<?php

declare(strict_types=1);

namespace App\Entity;

use App\ExchangeRate\SyncResult;
use App\ExchangeRate\SyncTrigger;
use App\Repository\SynchronizationRunRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: SynchronizationRunRepository::class)]
#[ORM\Index(name: 'sync_recent', columns: ['started_at', 'id'])]
#[ORM\Index(name: 'sync_status_recent', columns: ['status', 'started_at', 'id'])]
class SynchronizationRun
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 16)]
    public private(set) string $status = 'running';

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column]
    public private(set) int $imported = 0;

    #[ORM\Column]
    public private(set) int $skipped = 0;

    #[ORM\Column]
    public private(set) int $failedFeeds = 0;

    #[ORM\Column(nullable: true)]
    public private(set) ?string $failureSummary = null;

    public function __construct(
        #[ORM\Column(length: 16)]
        public readonly SyncTrigger $trigger,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public private(set) \DateTimeImmutable $startedAt,
    ) {
    }

    public static function queued(\DateTimeImmutable $requestedAt): self
    {
        $run = new self(SyncTrigger::Portal, $requestedAt);
        $run->status = 'queued';

        return $run;
    }

    public function start(\DateTimeImmutable $startedAt): void
    {
        $this->startedAt = $startedAt;
        $this->status = 'running';
    }

    public function finish(SyncResult $result, \DateTimeImmutable $finishedAt): void
    {
        $this->finishedAt = $finishedAt;
        $this->imported = $result->imported;
        $this->skipped = $result->skipped;
        $this->failedFeeds = $result->failedFeeds;
        $this->failureSummary = $result->failure?->value;
        $this->status = match (true) {
            0 === $result->failed => 'successful',
            $result->imported + $result->skipped > 0 => 'partial',
            default => 'failed',
        };
    }

    public function getDurationSeconds(): ?int
    {
        return $this->finishedAt instanceof \DateTimeImmutable ? $this->finishedAt->getTimestamp() - $this->startedAt->getTimestamp() : null;
    }
}
