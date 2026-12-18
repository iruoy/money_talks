<?php

declare(strict_types=1);

namespace App\ExchangeRate\FloatRates;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
final readonly class FloatRatesEntry
{
    public const string DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    private const string POSITIVE_DECIMAL = '/\A(?=[0-9.]*[1-9])[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?\z/';

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex('/\A[A-Z]{3}\z/')]
        public string $code,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        #[Assert\Regex('/\x00/', match: false)]
        public string $name,
        #[Assert\NotBlank]
        #[Assert\Regex(self::POSITIVE_DECIMAL)]
        public string $rate,
        #[Assert\NotBlank]
        #[Assert\Regex(self::POSITIVE_DECIMAL)]
        public string $inverseRate,
        #[Assert\NotBlank]
        #[Assert\DateTime(format: self::DATE_FORMAT)]
        public string $date,
    ) {
    }
}
