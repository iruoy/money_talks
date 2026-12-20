<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Entity\SynchronizationRun;
use App\ReadModel\AdminDashboardCounts;
use App\Repository\SynchronizationRunRepository;
use App\Scheduler\ExchangeRateSchedule;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('Admin:Dashboard')]
final readonly class Dashboard
{
    use DefaultActionTrait;

    public function __construct(
        private AdminDashboardCounts $counts,
        private LoggerInterface $logger,
        private SynchronizationRunRepository $runs,
    ) {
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

    /** @return array{latest: ?SynchronizationRun, successful: ?SynchronizationRun}|null */
    public function getSynchronizationSummary(): ?array
    {
        try {
            return ['latest' => $this->runs->latestAttempt(), 'successful' => $this->runs->lastSuccessful()];
        } catch (DatabaseException $exception) {
            $this->logger->error('Could not load synchronization history.', ['exception' => $exception]);

            return null;
        }
    }
}
