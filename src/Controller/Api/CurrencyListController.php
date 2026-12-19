<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Currency;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class CurrencyListController extends AbstractController
{
    #[Route('/api/v1/currencies', name: 'api_v1_currencies', methods: ['GET'])]
    public function __invoke(EntityManagerInterface $entityManager): JsonResponse
    {
        $currencies = $entityManager->getRepository(Currency::class)->findBy([], ['code' => 'ASC']);

        return $this->json([
            'currencies' => array_map(static fn (Currency $currency): array => [
                'code' => $currency->getCode(),
                'name' => $currency->getName(),
            ], $currencies),
        ]);
    }
}
