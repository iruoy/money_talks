<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Conversion\AmountConverter;
use App\Entity\Currency;
use App\ReadModel\ConversionResult;
use Brick\Money\Currency as MonetaryCurrency;
use Brick\Money\Exception\UnknownCurrencyException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

#[AsLiveComponent]
final class CurrencyConverter
{
    use DefaultActionTrait;

    #[LiveProp(writable: true, hydrateWith: 'hydrateText')]
    public string $amount = '1';

    #[LiveProp(writable: true, hydrateWith: 'hydrateText')]
    public string $sourceCurrency = '';

    /** @var array<string, string>|null */
    private ?array $sourceCurrencies = null;
    /** @var array<string, ConversionResult> */
    private array $results = [];
    /** @var array<string, string> */
    private array $validationErrors = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AmountConverter $converter,
    ) {
    }

    #[PostMount]
    public function initialize(): void
    {
        $currencies = $this->getSourceCurrencies();
        if ('' === $this->sourceCurrency) {
            $this->sourceCurrency = isset($currencies['EUR']) ? 'EUR' : (array_key_first($currencies) ?? '');
        }

        $this->convert();
    }

    #[PostHydrate]
    public function convert(): void
    {
        $this->results = $this->validationErrors = [];
        $currencies = $this->getSourceCurrencies();

        if (!isset($currencies[$this->sourceCurrency])) {
            if ([] !== $currencies || '' !== $this->sourceCurrency) {
                $this->validationErrors['sourceCurrency'] = 'Select a supported source currency.';
            }

            return;
        }

        try {
            $this->results = $this->converter->convert($this->amount, $this->sourceCurrency);
        } catch (\InvalidArgumentException $exception) {
            $this->validationErrors['amount'] = $exception->getMessage();
        }
    }

    /** @return array<string, string> Currency names indexed by code. */
    public function getSourceCurrencies(): array
    {
        if (null === $this->sourceCurrencies) {
            $this->sourceCurrencies = [];
            foreach ($this->entityManager->getRepository(Currency::class)->findBy([], ['code' => 'ASC']) as $currency) {
                $code = $currency->getCode();
                try {
                    MonetaryCurrency::of($code);
                } catch (UnknownCurrencyException) {
                    continue;
                }

                $this->sourceCurrencies[$code] = $currency->getName();
            }
        }

        return $this->sourceCurrencies;
    }

    /** @return array<string, ConversionResult> */
    public function getResults(): array
    {
        return $this->results;
    }

    /** @return array<string, string> */
    public function getValidationErrors(): array
    {
        return $this->validationErrors;
    }

    public function hydrateText(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
