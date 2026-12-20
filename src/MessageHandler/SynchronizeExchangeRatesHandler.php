<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\SynchronizationRun;
use App\ExchangeRate\LockedExchangeRateSynchronizer;
use App\ExchangeRate\SyncTrigger;
use App\Message\SynchronizeExchangeRates;
use App\Repository\SynchronizationRunRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final readonly class SynchronizeExchangeRatesHandler
{
    public function __construct(
        private LockedExchangeRateSynchronizer $synchronizer,
        private LoggerInterface $logger,
        private SynchronizationRunRepository $runs,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SynchronizeExchangeRates $message): void
    {
        $trigger = SyncTrigger::Scheduled;
        $run = null;
        if (null !== $message->portalRunId) {
            $trigger = SyncTrigger::Portal;
            $run = $this->runs->claimPortalRun($message->portalRunId, $this->clock->now());
            if (!$run instanceof SynchronizationRun) {
                return;
            }
        }

        try {
            $result = $this->synchronizer->synchronize($trigger, $run);
            if (!$result instanceof \App\ExchangeRate\SyncResult) {
                throw new \RuntimeException('Exchange rate synchronization is already running.');
            }
            if ($result->failed > 0) {
                throw new \RuntimeException(sprintf('Exchange rate synchronization reported failures (imported: %d, skipped: %d, failed: %d).', $result->imported, $result->skipped, $result->failed));
            }
        } catch (\Throwable $exception) {
            if (SyncTrigger::Portal === $trigger) {
                $this->logger->error('Portal exchange rate synchronization failed.', ['exception' => $exception]);

                throw new UnrecoverableMessageHandlingException($exception->getMessage(), previous: $exception);
            }

            $this->logger->error('Scheduled exchange rate synchronization failed.', ['exception' => $exception]);

            throw $exception;
        }
    }
}
