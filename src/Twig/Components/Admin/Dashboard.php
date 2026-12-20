<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Entity\SynchronizationRun;
use App\ExchangeRate\PortalSynchronizationQueue;
use App\ReadModel\AdminDashboardCounts;
use App\Repository\SynchronizationRunRepository;
use App\Scheduler\ExchangeRateSchedule;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('Admin:Dashboard')]
final class Dashboard
{
    use DefaultActionTrait;

    public ?string $queueError = null;

    public function __construct(
        private readonly AdminDashboardCounts $counts,
        private readonly LoggerInterface $logger,
        private readonly SynchronizationRunRepository $runs,
        private readonly PortalSynchronizationQueue $queue,
    ) {
    }

    #[LiveAction]
    public function synchronize(): void
    {
        try {
            if (!$this->queue->enqueue()) {
                $this->queueError = 'A synchronization is already queued or running.';
            }
        } catch (\Throwable $exception) {
            $this->logger->error('Could not queue exchange rate synchronization.', ['exception' => $exception]);
            $this->queueError = 'Synchronization could not be queued. Try again later.';
        }
    }

    /** @return array{users: int, allowedIps: int, currencies: int, currencyPairs: int}|null */
    public function getCounts(): ?array
    {
        try {
            return $this->counts->fetch();
        } catch (DatabaseException|\UnexpectedValueException $exception) {
            $this->logger->error('Could not load administration dashboard counts.', ['exception' => $exception]);

            return null;
        }
    }

    public function getScheduleIntervalHours(): int
    {
        return ExchangeRateSchedule::INTERVAL_HOURS;
    }

    /** @return array{latest: ?SynchronizationRun, successful: ?SynchronizationRun, pending: ?SynchronizationRun}|null */
    public function getSynchronizationSummary(): ?array
    {
        try {
            return [
                'pending' => $this->queue->pending(),
                'latest' => $this->runs->latestAttempt(),
                'successful' => $this->runs->lastSuccessful(),
            ];
        } catch (DatabaseException $exception) {
            $this->logger->error('Could not load synchronization history.', ['exception' => $exception]);

            return null;
        }
    }
}
