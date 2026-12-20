<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Entity\SynchronizationRun;
use App\Repository\SynchronizationRunRepository;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('Admin:Synchronizations')]
final class Synchronizations
{
    use DefaultActionTrait;

    private const int PAGE_SIZE = 20;

    #[LiveProp]
    public int $page = 1;

    public function __construct(private readonly SynchronizationRunRepository $runs)
    {
    }

    #[LiveAction]
    public function previous(): void
    {
        $this->page = max(1, $this->page - 1);
    }

    #[LiveAction]
    public function next(): void
    {
        $this->page = min($this->getPageCount(), $this->page + 1);
    }

    public function getPageCount(): int
    {
        return max(1, (int) ceil($this->runs->count() / self::PAGE_SIZE));
    }

    /** @return list<SynchronizationRun> */
    public function getRuns(): array
    {
        return $this->runs->recent(($this->page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
    }
}
