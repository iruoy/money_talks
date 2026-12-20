<?php

declare(strict_types=1);

namespace App\Command;

use App\ExchangeRate\LockedExchangeRateSynchronizer;
use App\ExchangeRate\SyncTrigger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: self::NAME, description: 'Synchronize exchange rates from FloatRates')]
final class UpdateExchangeRatesCommand extends Command
{
    private const string NAME = 'app:exchange-rates:update';
    private const int TEMPORARY_FAILURE = 75;

    public function __construct(
        private readonly LockedExchangeRateSynchronizer $synchronizer,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $result = $this->synchronizer->synchronize(SyncTrigger::Cli);
            if (!$result instanceof \App\ExchangeRate\SyncResult) {
                $io->warning('Exchange rate synchronization is already running. Try again later.');

                return self::TEMPORARY_FAILURE;
            }
        } catch (\Throwable $exception) {
            $this->logger->error('Exchange rate synchronization aborted.', ['exception' => $exception]);
            $io->error('Exchange rate synchronization aborted. See the application logs for details.');

            return Command::FAILURE;
        }

        $io->writeln(sprintf('Imported: %d, skipped: %d, failed: %d.', $result->imported, $result->skipped, $result->failed));

        if ($result->failed > 0) {
            $this->logger->error(
                'Exchange rate synchronization reported failures (imported: {imported}, skipped: {skipped}, failed: {failed}).',
                ['imported' => $result->imported, 'skipped' => $result->skipped, 'failed' => $result->failed],
            );
            $io->error('Exchange rate synchronization reported failures. See the application logs for details.');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
