<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Conversion\AmountConverter;
use App\Entity\Currency;
use App\ReadModel\ConversionResult;
use Brick\Money\Currency as MonetaryCurrency;
use Brick\Money\Exception\UnknownCurrencyException;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

#[AsLiveComponent]
final class CurrencyConverter
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    #[LiveProp(writable: true, hydrateWith: 'hydrateText')]
    public string $amount = '1';

    #[LiveProp(writable: true, hydrateWith: 'hydrateText', onUpdated: 'onSourceUpdated')]
    public string $sourceCurrency = '';

    #[LiveProp(writable: true, hydrateWith: 'hydrateText', onUpdated: 'onTargetUpdated')]
    public string $targetCurrency = '';

    private bool $sourceChanged = false;
    private bool $targetUpdated = false;

    /** @var array<string, string>|null */
    private ?array $sourceCurrencies = null;
    /** @var array<string, ConversionResult>|null */
    private ?array $results = null;
    /** @var array<string, string> */
    private array $validationErrors = [];
    private bool $rateDataFailed = false;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AmountConverter $converter,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[PostMount]
    public function initialize(): void
    {
        $this->results = $this->convert(useDefaultSource: true);
    }

    /** @return array<string, ConversionResult> */
    private function convert(bool $useDefaultSource = false): array
    {
        $this->validationErrors = [];
        $this->rateDataFailed = false;

        try {
            $currencies = $this->getSourceCurrencies();
            if ($useDefaultSource && '' === $this->sourceCurrency) {
                $this->sourceCurrency = isset($currencies['EUR']) ? 'EUR' : (array_key_first($currencies) ?? '');
            }

            if (!isset($currencies[$this->sourceCurrency])) {
                if ([] !== $currencies || '' !== $this->sourceCurrency) {
                    $this->validationErrors['sourceCurrency'] = 'Select a supported source currency.';
                }

                return [];
            }

            return $this->converter->convert($this->amount, $this->sourceCurrency);
        } catch (\InvalidArgumentException $exception) {
            $this->validationErrors['amount'] = $exception->getMessage();
        } catch (DatabaseException $exception) {
            $this->rateDataFailed = true;
            $this->logger->error('Could not load currency converter data.', ['exception' => $exception]);
        }

        return [];
    }

    public function onSourceUpdated(string $previousSource): void
    {
        $this->sourceChanged = $previousSource !== $this->sourceCurrency;
    }

    public function onTargetUpdated(): void
    {
        $this->targetUpdated = true;
    }

    #[PostHydrate]
    public function updateSelection(): void
    {
        if ($this->targetUpdated && isset($this->getResults()[$this->targetCurrency])) {
            $this->showHistory();
        } elseif ($this->sourceChanged || $this->targetUpdated) {
            $this->clearTarget();
        }
    }

    #[LiveAction]
    public function selectPair(#[LiveArg] mixed $sourceCode = null, #[LiveArg] mixed $targetCode = null): void
    {
        if ($sourceCode === $this->sourceCurrency && \is_string($targetCode) && isset($this->getResults()[$targetCode])) {
            $this->targetCurrency = $targetCode;
            $this->showHistory();
        }
    }

    #[LiveAction]
    public function swapCurrencies(): void
    {
        if ('' === $this->targetCurrency) {
            return;
        }

        [$this->sourceCurrency, $this->targetCurrency] = [$this->targetCurrency, $this->sourceCurrency];
        $this->results = null;
        $this->showHistory();
    }

    private function showHistory(): void
    {
        $this->emit('currencyPairSelected', ['sourceCode' => $this->sourceCurrency, 'targetCode' => $this->targetCurrency]);
    }

    private function clearTarget(): void
    {
        $this->targetCurrency = '';
        $this->emit('currencySourceChanged', componentName: 'ExchangeRateHistory');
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
        return $this->results ??= $this->convert();
    }

    /** @return array<string, string> */
    public function getValidationErrors(): array
    {
        return $this->validationErrors;
    }

    public function hasRateDataFailed(): bool
    {
        return $this->rateDataFailed;
    }

    /** @return list<string> */
    public function getMissingTargetCodes(): array
    {
        return array_keys(array_diff_key($this->getSourceCurrencies(), $this->getResults(), [$this->sourceCurrency => true]));
    }

    /** @return list<string> */
    public function getStaleTargetCodes(): array
    {
        // The feed publishes daily. Allow one extra day before marking a rate stale.
        $cutoff = $this->clock->now()->sub(new \DateInterval('PT48H'));

        return array_keys(array_filter($this->getResults(), static fn (ConversionResult $result): bool => $result->quote->publishedAt < $cutoff));
    }

    public function hydrateText(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
