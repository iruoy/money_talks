<?php

declare(strict_types=1);

namespace App\Command;

use App\ExchangeRate\FloatRates\FloatRatesClient;
use App\ExchangeRate\LockedExchangeRateSynchronizer;
use App\Repository\ExchangeRateImport;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressIndicator;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(name: 'app:exchange-rates:import-history', description: 'Fill gaps before the latest stored rates for one base currency using FloatRates historical XML')]
final class ImportExchangeRateHistoryCommand extends Command
{
    public function __construct(
        private readonly FloatRatesClient $client,
        private readonly ExchangeRateImport $import,
        private readonly ClockInterface $clock,
        private readonly LockFactory $locks,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Base currency code, for example EUR')] string $source,
        #[Argument('First date (YYYY-MM-DD)')] string $from,
        #[Argument('Last date inclusive (YYYY-MM-DD), defaults to the first date')] ?string $to = null,
    ): int {
        $source = strtoupper($source);
        $utc = new \DateTimeZone('UTC');
        $to ??= $from;
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $utc);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $utc);
        if (1 !== preg_match('/\A[A-Z]{3}\z/', $source)
            || false === $start || $start->format('Y-m-d') !== $from
            || false === $date || $date->format('Y-m-d') !== $to
            || $start > $date || $date >= $this->clock->now()->setTimezone($utc)->setTime(0, 0)) {
            $io->error('Provide a three-letter currency code and an ordered range of past UTC dates (YYYY-MM-DD).');

            return Command::INVALID;
        }

        $lock = $this->locks->createLock(LockedExchangeRateSynchronizer::LOCK_RESOURCE, ttl: null);
        if (!$lock->acquire()) {
            $io->warning('Exchange rate synchronization is already running. Try again later.');

            return 75;
        }

        $imported = $skipped = 0;
        $roundedToZero = [];
        $progress = new ProgressIndicator($io);
        try {
            $progress->start(sprintf('Importing %s from %s to %s', $source, $from, $to));
            while ($date >= $start) {
                $progress->setMessage(sprintf('Fetching %s for %s (imported: %d, skipped: %d)', $source, $date->format('Y-m-d'), $imported, $skipped));
                $history = $this->client->fetchHistory($source, $date);
                if ($history->publishedAt < $start) {
                    break;
                }

                $written = $this->import->storeHistory($history, $this->clock->now());
                $imported += $written;
                $skipped += \count($history->quotes) - $written + \count($history->roundedToZero);
                array_push($roundedToZero, ...$history->roundedToZero);
                $date = $history->publishedAt->modify('-1 day');
                $progress->advance();
            }
        } catch (\Exception $exception) {
            $io->error(sprintf('Import stopped at %s on %s after %d imports. %s', $source, $date->format('Y-m-d'), $imported, $exception->getMessage()));

            return Command::FAILURE;
        } finally {
            $lock->release();
        }

        $progress->finish(sprintf('Imported: %d, skipped: %d.', $imported, $skipped));
        if ([] !== $roundedToZero) {
            $io->writeln(sprintf('Skipped quotes rounded to zero for %s.', implode(', ', array_unique($roundedToZero))));
        }

        return Command::SUCCESS;
    }
}
