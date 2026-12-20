<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Repository\ExchangeRateRepository;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * @phpstan-import-type CurrencyRow from ExchangeRateRepository
 * @phpstan-import-type LatestPair from ExchangeRateRepository
 */
#[AsLiveComponent('Admin:ExchangeRates')]
final class ExchangeRates
{
    use DefaultActionTrait;

    public const int PAGE_SIZE = 15;

    #[LiveProp(writable: true, onUpdated: 'resetPairPage')]
    public string $search = '';

    #[LiveProp]
    public int $currencyPage = 1;

    #[LiveProp]
    public int $pairPage = 1;

    #[LiveProp]
    public ?string $firstCode = null;

    #[LiveProp]
    public ?string $secondCode = null;

    /** @var list<LatestPair>|null */
    private ?array $pairRows = null;

    public function __construct(
        private readonly ExchangeRateRepository $rates,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function resetPairPage(): void
    {
        $this->pairPage = 1;
        $this->pairRows = null;
        $this->firstCode = $this->secondCode = null;
    }

    #[LiveAction]
    public function changePage(#[LiveArg] mixed $list, #[LiveArg] mixed $step): void
    {
        if (!\in_array($step, [-1, 1], true)) {
            return;
        }

        if ('currencies' === $list && (-1 === $step ? $this->currencyPage > 1 : \count($this->getCurrencies() ?? []) > self::PAGE_SIZE)) {
            $this->currencyPage += $step;
        }

        if ('pairs' === $list && (-1 === $step ? $this->pairPage > 1 : \count($this->getPairs() ?? []) > self::PAGE_SIZE)) {
            $this->pairPage += $step;
            $this->pairRows = null;
            $this->firstCode = $this->secondCode = null;
        }
    }

    #[LiveAction]
    public function selectPair(#[LiveArg] mixed $firstCode, #[LiveArg] mixed $secondCode): void
    {
        foreach (array_slice($this->getPairs() ?? [], 0, self::PAGE_SIZE) as $pair) {
            if ($firstCode === $pair['firstCode'] && $secondCode === $pair['secondCode']) {
                $this->firstCode = $pair['firstCode'];
                $this->secondCode = $pair['secondCode'];

                return;
            }
        }
    }

    public function getPageSize(): int
    {
        return self::PAGE_SIZE;
    }

    /** @return list<CurrencyRow>|null */
    public function getCurrencies(): ?array
    {
        try {
            return $this->rates->findCurrencyPage(self::PAGE_SIZE + 1, ($this->currencyPage - 1) * self::PAGE_SIZE);
        } catch (DatabaseException $exception) {
            $this->logger->error('Could not load stored currencies.', ['exception' => $exception]);

            return null;
        }
    }

    /** @return list<LatestPair>|null */
    public function getPairs(): ?array
    {
        try {
            return $this->pairRows ??= $this->rates->findLatestPairPage($this->search, self::PAGE_SIZE + 1, ($this->pairPage - 1) * self::PAGE_SIZE);
        } catch (DatabaseException $exception) {
            $this->logger->error('Could not load stored exchange rates.', ['exception' => $exception]);

            return null;
        }
    }
}
