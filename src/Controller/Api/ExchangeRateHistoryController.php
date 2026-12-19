<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Api\CurrencySelection;
use App\Api\ExchangeRateHistoryQuery;
use App\Entity\CurrencyPair;
use App\ExchangeRate\ExchangeRateHistory;
use App\ReadModel\ExchangeRateQuote;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;

final class ExchangeRateHistoryController extends AbstractController
{
    public function __construct(
        private readonly CurrencySelection $currencies,
        private readonly EntityManagerInterface $entityManager,
        private readonly ExchangeRateHistory $history,
    ) {
    }

    #[Route('/api/v1/rates/{source}/{target}/history', name: 'api_v1_rate_history', methods: ['GET'])]
    public function __invoke(
        string $source,
        string $target,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ExchangeRateHistoryQuery $query = new ExchangeRateHistoryQuery(),
    ): JsonResponse {
        $this->currencies->validate($source, $target);

        [$firstCode, $secondCode] = strcmp($source, $target) < 0 ? [$source, $target] : [$target, $source];
        $pair = $this->entityManager->getRepository(CurrencyPair::class)->findOneBy([
            'firstCurrency' => $firstCode,
            'secondCurrency' => $secondCode,
        ]);
        if (null === $pair) {
            throw $this->createNotFoundException();
        }

        return $this->json([
            'source' => $source,
            'target' => $target,
            'rates' => array_map(static fn (ExchangeRateQuote $quote): array => [
                'rate' => $quote->rate,
                'publishedAt' => $quote->publishedAt,
            ], $this->history->forPair($source, $target, $query->days)),
        ], context: [
            DateTimeNormalizer::FORMAT_KEY => 'Y-m-d\TH:i:s\Z',
            DateTimeNormalizer::TIMEZONE_KEY => 'UTC',
        ]);
    }
}
