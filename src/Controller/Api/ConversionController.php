<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Api\AllConversionsResponse;
use App\Api\ConversionQuery;
use App\Api\CurrencySelection;
use App\Api\PairConversionResponse;
use App\Api\TargetConversion;
use App\Conversion\AmountConverter;
use App\Conversion\MonetaryAmountValidator;
use App\ReadModel\ConversionResult;
use Brick\Money\Money;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\SerializerInterface;

#[Route('/api/v1/convert', methods: ['GET'], format: 'json')]
final readonly class ConversionController
{
    public function __construct(
        private CurrencySelection $currencies,
        private MonetaryAmountValidator $validator,
        private AmountConverter $converter,
        private SerializerInterface $serializer,
    ) {
    }

    #[Route('/{source}/{target}', name: 'api_v1_convert_pair')]
    public function pair(
        string $source,
        string $target,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ConversionQuery $query,
    ): JsonResponse {
        $this->currencies->validate($source, $target);
        $money = $this->validateAmount($query, $source);
        $result = $this->converter->convertPair($money, $target);
        if (!$result instanceof ConversionResult) {
            throw new ServiceUnavailableHttpException(message: 'No usable rate is available for this currency pair.');
        }

        return $this->json(new PairConversionResponse(
            $source,
            $target,
            (string) $money->getAmount(),
            (string) $result->amount->getAmount(),
            $result->quote->rate,
            $result->quote->publishedAt,
        ));
    }

    #[Route('/{source}', name: 'api_v1_convert_all')]
    public function all(
        string $source,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ConversionQuery $query,
    ): JsonResponse {
        $this->currencies->validate($source);
        $money = $this->validateAmount($query, $source);
        $results = $this->converter->convertAll($money);
        if ([] === $results) {
            throw new ServiceUnavailableHttpException(message: 'No usable rates are available for this source currency.');
        }

        $conversions = array_map(static fn (ConversionResult $result): TargetConversion => new TargetConversion(
            $result->quote->targetCode,
            (string) $result->amount->getAmount(),
            $result->quote->rate,
            $result->quote->publishedAt,
        ), array_values($results));

        return $this->json(new AllConversionsResponse($source, (string) $money->getAmount(), $conversions));
    }

    private function validateAmount(ConversionQuery $query, string $source): Money
    {
        try {
            return $this->validator->validate($query->amount, $source);
        } catch (\InvalidArgumentException $exception) {
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }
    }

    private function json(PairConversionResponse|AllConversionsResponse $response): JsonResponse
    {
        return JsonResponse::fromJsonString($this->serializer->serialize($response, 'json', [
            DateTimeNormalizer::FORMAT_KEY => 'Y-m-d\TH:i:s\Z',
            DateTimeNormalizer::TIMEZONE_KEY => 'UTC',
        ]));
    }
}
