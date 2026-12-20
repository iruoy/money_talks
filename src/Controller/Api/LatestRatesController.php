<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Api\CurrencySelection;
use App\ReadModel\ExchangeRateQuote;
use App\Repository\ExchangeRateRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;

final class LatestRatesController extends AbstractController
{
    private const array SERIALIZATION_CONTEXT = [
        DateTimeNormalizer::FORMAT_KEY => 'Y-m-d\TH:i:s\Z',
        DateTimeNormalizer::TIMEZONE_KEY => 'UTC',
    ];

    public function __construct(
        private readonly CurrencySelection $currencies,
        private readonly ExchangeRateRepository $rates,
    ) {
    }

    #[Route('/api/v1/rates/{source}', name: 'api_v1_rates', methods: ['GET'])]
    public function forSource(string $source): JsonResponse
    {
        $this->currencies->validate($source);
        $quotes = $this->rates->findLatestForSource($source);
        if ([] === $quotes) {
            throw new ServiceUnavailableHttpException(message: 'No rates are available for this source currency.');
        }

        return $this->json([
            'source' => $source,
            'rates' => array_map(self::quoteData(...), $quotes),
        ], context: self::SERIALIZATION_CONTEXT);
    }

    #[Route('/api/v1/rates/{source}/{target}', name: 'api_v1_latest_rate', methods: ['GET'])]
    public function forPair(string $source, string $target): JsonResponse
    {
        $this->currencies->validate($source, $target);
        $quote = $this->rates->findLatestForPair($source, $target);
        if (!$quote instanceof ExchangeRateQuote) {
            throw new ServiceUnavailableHttpException(message: 'No rate is available for this currency pair.');
        }

        return $this->json([
            'source' => $source,
            ...self::quoteData($quote),
        ], context: self::SERIALIZATION_CONTEXT);
    }

    /**
     * @return array{target: string, rate: string, publishedAt: \DateTimeImmutable}
     */
    private static function quoteData(ExchangeRateQuote $quote): array
    {
        return [
            'target' => $quote->targetCode,
            'rate' => $quote->rate,
            'publishedAt' => $quote->publishedAt,
        ];
    }
}
