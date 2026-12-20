<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\ExchangeRate\LockedExchangeRateSynchronizer;
use App\ExchangeRate\PortalSynchronizationFailed;
use App\ExchangeRate\SyncResult;
use App\ExchangeRate\SyncTrigger;
use App\Message\SynchronizeExchangeRates;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final readonly class SynchronizeExchangeRatesHandler
{
    public function __construct(
        private LockedExchangeRateSynchronizer $synchronizer,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SynchronizeExchangeRates $message): void
    {
        if (null !== $message->portalRunId) {
            try {
                $this->synchronizer->synchronizePortal($message->portalRunId);
            } catch (PortalSynchronizationFailed $exception) {
                $this->logger->error('Portal exchange rate synchronization failed.', ['exception' => $exception]);

                throw new UnrecoverableMessageHandlingException($exception->getMessage(), previous: $exception);
            }

            return;
        }

        try {
            $result = $this->synchronizer->synchronize(SyncTrigger::Scheduled);
            if (!$result instanceof SyncResult) {
                throw new \RuntimeException('Exchange rate synchronization is already running.');
            }
            if ($result->failed > 0) {
                throw new \RuntimeException(sprintf('Exchange rate synchronization reported failures (imported: %d, skipped: %d, failed: %d).', $result->imported, $result->skipped, $result->failed));
            }
        } catch (\Throwable $exception) {
            $this->logger->error('Scheduled exchange rate synchronization failed.', ['exception' => $exception]);

            throw $exception;
        }
    }
}
