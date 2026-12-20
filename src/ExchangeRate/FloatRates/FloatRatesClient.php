<?php

namespace App\ExchangeRate\FloatRates;

use Brick\Money\CurrencyType;
use Brick\Money\IsoCurrencyProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class FloatRatesClient
{
    private const int CONCURRENCY = 6;
    private const array RETRYABLE_STATUSES = [408, 500, 502, 503, 504];

    private string $origin;

    public function __construct(
        private HttpClientInterface $httpClient,
        #[Autowire(env: 'FLOATRATES_ORIGIN')]
        string $origin,
    ) {
        $origin = rtrim($origin, '/');
        $parts = parse_url($origin);
        $host = $parts['host'] ?? '';
        if ('https://'.$host !== $origin || false === filter_var($host, \FILTER_VALIDATE_DOMAIN, \FILTER_FLAG_HOSTNAME)) {
            throw new \InvalidArgumentException('The FloatRates origin must be an HTTPS URL with a hostname and no path or port.');
        }

        $this->origin = $origin;
    }

    /**
     * @throws FloatRatesDiscoveryException if the index cannot be downloaded or lists no usable feeds
     */
    public function fetchFeeds(): FloatRatesFetchResult
    {
        $index = $this->downloadBatch(['index' => '/json-feeds.html'], 'text/html');
        if (isset($index->errors['index'])) {
            throw new FloatRatesDiscoveryException('Could not download the FloatRates feed index: '.$index->errors['index']);
        }

        $paths = $this->discoverFeeds($index->bodies['index']);
        if ([] === $paths) {
            throw new FloatRatesDiscoveryException('The FloatRates feed index lists no usable JSON feeds.');
        }

        $bodies = $errors = [];
        foreach (array_chunk($paths, self::CONCURRENCY, true) as $batch) {
            $result = $this->downloadBatch($batch, 'application/json');
            $bodies += $result->bodies;
            $errors += $result->errors;
        }

        return new FloatRatesFetchResult($bodies, $errors);
    }

    public function fetchHistory(string $source, \DateTimeImmutable $date): FloatRatesHistory
    {
        $path = '/historical-exchange-rates.html?'.http_build_query([
            'currency_date' => $date->format('Y-m-d'),
            'base_currency_code' => $source,
            'format_type' => 'xml',
        ]);
        $result = $this->downloadBatch([$source => $path], 'text/xml');
        if (isset($result->errors[$source])) {
            throw new \RuntimeException('Could not download FloatRates history: '.$result->errors[$source]);
        }

        return FloatRatesHistory::fromXml($result->bodies[$source], $source, $date);
    }

    /**
     * @return array<string, string>
     */
    private function discoverFeeds(string $html): array
    {
        if ('' === $html) {
            return [];
        }

        $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR, 'UTF-8');
        $origin = preg_quote($this->origin, '~');
        $currencies = IsoCurrencyProvider::getInstance()->getAvailableCurrencies();
        $paths = [];
        foreach ($document->querySelectorAll('a[href]') as $link) {
            if (1 !== preg_match('~\A(?:'.$origin.'/|/?)daily/([a-z]{3})\.json\z~i', trim($link->getAttribute('href') ?? ''), $matches)) {
                continue;
            }

            // FloatRates still lists withdrawn currencies whose feeds return PHP notices.
            $code = strtoupper($matches[1]);
            if (isset($currencies[$code]) && CurrencyType::IsoHistorical === $currencies[$code]->getCurrencyType()) {
                continue;
            }

            $paths[$code] = '/daily/'.strtolower($code).'.json';
        }

        return $paths;
    }

    /**
     * @param array<string, string> $paths
     */
    private function downloadBatch(array $paths, string $accept): FloatRatesFetchResult
    {
        $bodies = $errors = [];
        for ($attempt = 0; $attempt < 2 && [] !== $paths; ++$attempt) {
            $responses = $retry = [];
            foreach ($paths as $source => $path) {
                try {
                    $responses[$source] = $this->httpClient->request('GET', $this->origin.$path, [
                        'headers' => ['Accept' => $accept],
                        'max_redirects' => 0,
                        'timeout' => 5.0,
                        'max_duration' => 10.0,
                    ]);
                } catch (TransportExceptionInterface $exception) {
                    $errors[$source] = $exception->getMessage();
                    $retry[$source] = $path;
                }
            }

            foreach ($responses as $source => $response) {
                try {
                    $status = $response->getStatusCode();
                    if ($status < 200 || $status >= 300) {
                        $errors[$source] = \sprintf('HTTP %d', $status);
                        // Leave provider-scheduled retries to the next sync rather than waiting inside a batch.
                        if (\in_array($status, self::RETRYABLE_STATUSES, true) && !isset($response->getHeaders(false)['retry-after'])) {
                            $retry[$source] = $paths[$source];
                        }

                        continue;
                    }

                    $bodies[$source] = $response->getContent(false);
                    unset($errors[$source]);
                } catch (TransportExceptionInterface $exception) {
                    $errors[$source] = $exception->getMessage();
                    $retry[$source] = $paths[$source];
                } finally {
                    $response->cancel();
                }
            }

            $paths = $retry;
        }

        return new FloatRatesFetchResult($bodies, $errors);
    }
}
