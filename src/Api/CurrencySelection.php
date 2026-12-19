<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Currency;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class CurrencySelection
{
    public function __construct(
        private ValidatorInterface $validator,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function validate(string $source, ?string $target = null): void
    {
        $codes = null === $target ? [$source] : [$source, $target];
        $constraints = [new Assert\NotBlank(), new Assert\Regex('/\A[A-Z]{3}\z/')];

        foreach ($codes as $code) {
            if (0 !== $this->validator->validate($code, $constraints)->count()) {
                throw new BadRequestHttpException('Currency codes must be three uppercase ASCII letters.');
            }
        }

        if ($source === $target) {
            throw new BadRequestHttpException('The source and target currencies must be different.');
        }

        foreach ($codes as $code) {
            if (null === $this->entityManager->find(Currency::class, $code)) {
                throw new NotFoundHttpException('The currency is not available.');
            }
        }
    }
}
