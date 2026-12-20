<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Repository\SynchronizationRunRepository;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\Pagination\LiveComponent\ComponentWithPaginationTrait;
use Symfony\UX\Pagination\PaginationBuilder;
use Symfony\UX\Pagination\PaginatorInterface;

#[AsLiveComponent('Admin:Synchronizations')]
final class Synchronizations
{
    use ComponentWithPaginationTrait;
    use DefaultActionTrait;

    public function __construct(
        private readonly SynchronizationRunRepository $runs,
        private readonly PaginatorInterface $paginator,
    ) {
    }

    public function setPage(int $page): void
    {
        $this->page = max(1, $page);
    }

    protected function createPagination(): PaginationBuilder
    {
        return $this->paginator->fromCallbacks($this->runs->recent(...), $this->runs->count(...));
    }
}
