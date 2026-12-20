<?php

declare(strict_types=1);

namespace App\Tests\Scheduler;

use App\Message\SynchronizeExchangeRates;
use App\Scheduler\ExchangeRateSchedule;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Scheduler\Generator\MessageGenerator;

final class ExchangeRateScheduleTest extends TestCase
{
    public function testDispatchesEveryTwelveHours(): void
    {
        $clock = new MockClock('2026-12-19 00:00:00 UTC');
        $generator = new MessageGenerator(new ExchangeRateSchedule(), 'exchange_rates', $clock);

        $this->assertCount(0, iterator_to_array($generator->getMessages(), false));
        $clock->sleep(12 * 60 * 60 - 1);
        $this->assertCount(0, iterator_to_array($generator->getMessages(), false));
        $clock->sleep(1);
        $messages = iterator_to_array($generator->getMessages(), false);
        $this->assertCount(1, $messages);
        $this->assertInstanceOf(SynchronizeExchangeRates::class, current($messages));
        $clock->sleep(12 * 60 * 60);
        $messages = iterator_to_array($generator->getMessages(), false);
        $this->assertCount(1, $messages);
        $this->assertInstanceOf(SynchronizeExchangeRates::class, current($messages));
    }
}
