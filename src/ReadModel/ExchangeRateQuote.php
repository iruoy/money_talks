<?php

declare(strict_types=1);

namespace App\ReadModel;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ExchangeRateQuote
{
    public function __construct(
        public string $sourceCode,
        public string $targetCode,
        public string $rate,
        public \DateTimeImmutable $publishedAt,
        public \DateTimeImmutable $retrievedAt,
    ) {
    }

    public function isStaleAt(\DateTimeImmutable $now): bool
    {
        $start = $this->publishedAt->setTimezone(new \DateTimeZone('UTC'));
        if ((int) $start->format('N') >= 6) {
            $start = $start->modify('next Monday');
        }

        return $now > $start->modify('+2 weekdays');
    }
}
