<?php

declare(strict_types=1);

namespace App\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
final readonly class ConversionQuery
{
    public function __construct(
        #[Assert\NotBlank]
        public string $amount = '',
    ) {
    }
}
