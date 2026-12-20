<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Message\SynchronizeExchangeRates;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

#[AsSchedule('exchange_rates')]
final class ExchangeRateSchedule implements ScheduleProviderInterface
{
    public const int INTERVAL_HOURS = 12;

    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(RecurringMessage::every(self::INTERVAL_HOURS.' hours', new SynchronizeExchangeRates()));
    }
}
