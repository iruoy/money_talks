<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\ExchangeRate\ExchangeRateHistory as HistoryQuery;
use App\ReadModel\ExchangeRateQuote;
use Brick\Money\Currency;
use Brick\Money\Exception\UnknownCurrencyException;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent]
final class ExchangeRateHistory
{
    use DefaultActionTrait;

    private const array PERIODS = ['7', '30', '90', 'all'];

    #[LiveProp]
    public ?string $sourceCode = null;

    #[LiveProp]
    public ?string $targetCode = null;

    #[LiveProp]
    public string $period = '30';

    /** @var list<ExchangeRateQuote>|null */
    private ?array $quotes = null;
    private bool $rateDataFailed = false;

    public function __construct(
        private readonly HistoryQuery $history,
        private readonly LoggerInterface $logger,
        private readonly ChartBuilderInterface $chartBuilder,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[LiveListener('currencyPairSelected')]
    public function selectPair(#[LiveArg] mixed $sourceCode = null, #[LiveArg] mixed $targetCode = null): void
    {
        if (!\is_string($sourceCode) || !\is_string($targetCode) || $sourceCode === $targetCode) {
            return;
        }

        try {
            Currency::of($sourceCode);
            Currency::of($targetCode);
        } catch (UnknownCurrencyException) {
            return;
        }

        $this->sourceCode = $sourceCode;
        $this->targetCode = $targetCode;
        $this->resetQuotes();
    }

    #[LiveListener('currencySourceChanged')]
    public function clearPair(): void
    {
        $this->sourceCode = $this->targetCode = null;
        $this->resetQuotes();
    }

    #[LiveAction]
    public function selectPeriod(#[LiveArg] mixed $period = null): void
    {
        if (null === $this->sourceCode || !\in_array($period, self::PERIODS, true)) {
            return;
        }

        $this->period = $period;
        $this->resetQuotes();
    }

    #[LiveAction]
    public function switchDirection(): void
    {
        [$this->sourceCode, $this->targetCode] = [$this->targetCode, $this->sourceCode];
        $this->resetQuotes();
    }

    /** @return list<ExchangeRateQuote> */
    public function getQuotes(): array
    {
        if (null !== $this->quotes) {
            return $this->quotes;
        }

        if (null === $this->sourceCode || null === $this->targetCode) {
            return $this->quotes = [];
        }

        try {
            return $this->quotes = $this->history->forPair($this->sourceCode, $this->targetCode, $this->period);
        } catch (DatabaseException $exception) {
            $this->rateDataFailed = true;
            $this->logger->error('Could not load exchange rate history.', ['exception' => $exception]);

            return $this->quotes = [];
        }
    }

    public function hasRateDataFailed(): bool
    {
        $this->getQuotes();

        return $this->rateDataFailed;
    }

    public function getChart(): ?Chart
    {
        $quotes = $this->getQuotes();
        if ([] === $quotes) {
            return null;
        }

        $label = $this->translator->trans('%target% per 1 %source%', [
            '%target%' => $quotes[0]->targetCode,
            '%source%' => $quotes[0]->sourceCode,
        ]);

        return $this->chartBuilder->createChart(Chart::TYPE_LINE)
            ->setData([
                'labels' => array_map(static fn (ExchangeRateQuote $quote): string => $quote->publishedAt->format('Y-m-d'), $quotes),
                'datasets' => [[
                    'label' => $label,
                    'data' => array_column($quotes, 'rate'),
                    'borderColor' => '#3b82f6',
                    'backgroundColor' => '#3b82f6',
                    'pointRadius' => 1 === \count($quotes) ? 4 : 0,
                ]],
            ])
            ->setOptions([
                'maintainAspectRatio' => false,
                'interaction' => ['intersect' => false],
                'plugins' => ['legend' => ['display' => false]],
                'scales' => [
                    'x' => ['title' => ['display' => true, 'text' => $this->translator->trans('Publication date')]],
                    'y' => ['title' => ['display' => true, 'text' => $label]],
                ],
            ]);
    }

    private function resetQuotes(): void
    {
        $this->quotes = null;
        $this->rateDataFailed = false;
    }
}
