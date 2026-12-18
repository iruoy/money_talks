<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_currency_pair_currencies', columns: ['first_currency_code', 'second_currency_code'])]
class CurrencyPair
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'first_currency_code', referencedColumnName: 'code', nullable: false)]
    private Currency $firstCurrency;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'second_currency_code', referencedColumnName: 'code', nullable: false)]
    private Currency $secondCurrency;

    public function __construct(Currency $firstCurrency, Currency $secondCurrency)
    {
        $order = strcmp($firstCurrency->getCode(), $secondCurrency->getCode());
        if (0 === $order) {
            throw new \InvalidArgumentException('A currency pair must contain two different currency codes.');
        }

        if ($order > 0) {
            [$firstCurrency, $secondCurrency] = [$secondCurrency, $firstCurrency];
        }

        $this->firstCurrency = $firstCurrency;
        $this->secondCurrency = $secondCurrency;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFirstCurrency(): Currency
    {
        return $this->firstCurrency;
    }

    public function getSecondCurrency(): Currency
    {
        return $this->secondCurrency;
    }
}
