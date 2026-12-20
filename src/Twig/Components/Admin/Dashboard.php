<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\ReadModel\AdminDashboardCounts;
use App\Scheduler\ExchangeRateSchedule;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('Admin:Dashboard')]
final class Dashboard
{
    use DefaultActionTrait;

    public function __construct(
        private readonly AdminDashboardCounts $counts,
        private readonly LoggerInterface $logger,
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
}
