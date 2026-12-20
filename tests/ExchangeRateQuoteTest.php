<?php

declare(strict_types=1);

namespace App\Tests;

use App\ReadModel\ExchangeRateQuote;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ExchangeRateQuoteTest extends TestCase
{
    #[TestWith(['2026-12-15T12:34:56Z', '2026-12-17T12:34:56Z'], 'Tuesday to Thursday')]
    #[TestWith(['2026-12-17T12:34:56Z', '2026-12-21T12:34:56Z'], 'Thursday to Monday')]
    #[TestWith(['2026-12-18T22:55:02Z', '2026-12-22T22:55:02Z'], 'Friday to Tuesday')]
    #[TestWith(['2026-12-18T20:00:00-05:00', '2026-12-23T00:00:00Z'], 'Saturday in UTC')]
    public function testRatesBecomeStaleAfter48WeekdayHours(string $publication, string $lastFreshInstant): void
    {
        $publishedAt = new \DateTimeImmutable($publication);
        $quote = new ExchangeRateQuote('EUR', 'USD', '1.2', $publishedAt, $publishedAt);
        $limit = new \DateTimeImmutable($lastFreshInstant);

        $this->assertFalse($quote->isStaleAt($limit));
        $this->assertTrue($quote->isStaleAt($limit->modify('+1 second')));
    }
}
