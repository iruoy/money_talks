<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use App\ExchangeRate\FloatRates\FloatRatesClient;
use App\ExchangeRate\FloatRates\FloatRatesDiscoveryException;
use App\ExchangeRate\FloatRates\FloatRatesParser;
use App\Repository\ExchangeRateImport;
use Doctrine\DBAL\Exception;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final readonly class ExchangeRateSynchronizer
{
    public function __construct(
        private FloatRatesClient $client,
        private FloatRatesParser $parser,
        private ExchangeRateImport $import,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function synchronize(): SyncResult
    {
        try {
            $feeds = $this->client->fetchFeeds();
        } catch (FloatRatesDiscoveryException $exception) {
            $this->logger->error('FloatRates discovery failed.', ['exception' => $exception]);

            return new SyncResult(0, 0, 1, failure: SyncFailure::Discovery);
        }

        $retrievedAt = $this->clock->now();
        $failed = $failedFeeds = \count($feeds->errors);
        foreach ($feeds->errors as $source => $error) {
            $this->logger->error('FloatRates download failed for {source}: {error}', ['source' => $source, 'error' => $error]);
        }

        $currencies = $publications = [];
        foreach ($feeds->bodies as $source => $body) {
            $result = $this->parser->parse($source, $body);
            if ([] !== $result->errors) {
                ++$failedFeeds;
            }
            foreach ($result->errors as $error) {
                ++$failed;
                $this->logger->warning('Rejected FloatRates data for {source}: {error}', ['source' => $source, 'error' => $error]);
            }

            foreach ($result->observations as $observation) {
                $target = $observation->targetCode;
                $currencies[$source] ??= $source;
                $currencies[$target] = $observation->targetName;
                [$first, $second] = $source < $target ? [$source, $target] : [$target, $source];
                $published = $observation->publishedAt->format('c');
                $key = $first.$second.$published;
                $publications[$key] ??= ['first' => $first, 'second' => $second, 'published' => $published];
                $publications[$key][$source === $first ? 'forward' : 'reverse'] = $observation->rate;
                $publications[$key][$source === $first ? 'inverse_reverse' : 'inverse_forward'] = $observation->inverseRate;
            }
        }

        if ([] === $publications) {
            return new SyncResult(0, 0, $failed, $failedFeeds, SyncFailure::Feed);
        }

        try {
            $imported = $this->import->store($currencies, array_values($publications), $retrievedAt);
        } catch (Exception $exception) {
            $this->logger->error('Could not store FloatRates observations.', ['exception' => $exception]);

            return new SyncResult(0, 0, $failed + \count($publications), $failedFeeds, SyncFailure::Storage);
        }

        return new SyncResult($imported, \count($publications) - $imported, $failed, $failedFeeds, $failedFeeds > 0 ? SyncFailure::Feed : null);
    }
}
