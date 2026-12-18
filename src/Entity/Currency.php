<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Currency
{
    #[ORM\Id]
    #[ORM\Column(length: 3)]
    private string $code;

    #[ORM\Column(length: 255)]
    private string $name;

    public function __construct(string $code, string $name)
    {
        if (1 !== preg_match('/\A[A-Z]{3}\z/', $code)) {
            throw new \InvalidArgumentException('A currency code must be three uppercase ASCII letters.');
        }

        $this->code = $code;
        $this->name = $name;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): string
    {
        return $this->name;
    }
}
