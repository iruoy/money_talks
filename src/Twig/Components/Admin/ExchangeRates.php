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
use Symfony\UX\Pagination\Pagination;
use Symfony\UX\Pagination\PaginationBuilder;
use Symfony\UX\Pagination\PaginatorInterface;

#[AsLiveComponent('Admin:ExchangeRates')]
final class ExchangeRates
{
    use DefaultActionTrait;

    public const int PAGE_SIZE = 15;

    #[LiveProp(writable: true, onUpdated: 'resetPairPage', url: true)]
    public string $search = '';

    #[LiveProp(writable: true, url: true)]
    public int $currencyPage = 1;

    #[LiveProp(writable: true, onUpdated: 'clearSelection', url: true)]
    public int $pairPage = 1;

    #[LiveProp]
    public ?string $firstCode = null;

    #[LiveProp]
    public ?string $secondCode = null;

    /** @var Pagination<mixed>|null */
    private ?Pagination $pairs = null;

    public function __construct(
        private readonly ExchangeRateRepository $rates,
        private readonly PaginatorInterface $paginator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function resetPairPage(): void
    {
        $this->pairPage = 1;
        $this->clearSelection();
    }

    public function clearSelection(): void
    {
        $this->pairs = null;
        $this->firstCode = $this->secondCode = null;
    }

    #[LiveAction]
    public function selectPair(#[LiveArg] string $firstCode, #[LiveArg] string $secondCode): void
    {
        foreach ($this->getPairs() ?? [] as $pair) {
            if (\is_array($pair) && $firstCode === $pair['first_currency_code'] && $secondCode === $pair['second_currency_code']) {
                $this->firstCode = $firstCode;
                $this->secondCode = $secondCode;

                return;
            }
        }
    }

    /** @return Pagination<mixed>|null */
    public function getCurrencies(): ?Pagination
    {
        return $this->paginate($this->paginator->query($this->rates->currenciesQuery()), 'currencyPage', $this->currencyPage);
    }

    /** @return Pagination<mixed>|null */
    public function getPairs(): ?Pagination
    {
        return $this->pairs ??= $this->paginate($this->paginator->fromCallbacks(
            fn (int $offset, int $limit): array => $this->rates->findLatestPairPage($this->search, $offset, $limit),
            fn (): int => $this->rates->countPairs($this->search),
        ), 'pairPage', $this->pairPage);
    }

    /** @return Pagination<mixed>|null */
    private function paginate(PaginationBuilder $builder, string $parameter, int $page): ?Pagination
    {
        $pagination = $builder->lookahead()
            ->perPage(self::PAGE_SIZE)
            ->route('admin_exchange_rates')
            ->pageParameter($parameter)
            ->discardQueryString()
            ->queryParameters([
                'search' => '' === $this->search ? null : $this->search,
                'pairPage' => $this->pairPage > 1 ? $this->pairPage : null,
                'currencyPage' => $this->currencyPage > 1 ? $this->currencyPage : null,
            ])
            ->paginate(max(1, $page));

        try {
            $pagination->getItems();

            return $pagination;
        } catch (DatabaseException $exception) {
            $this->logger->error('Could not load stored exchange rate data.', ['exception' => $exception]);

            return null;
        }
    }
}
