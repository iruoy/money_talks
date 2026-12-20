<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Entity\AllowedIp;
use App\Repository\AllowedIpRepository;
use App\Security\AllowedIpManager;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('Admin:AllowedIps')]
final class AllowedIps
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    #[LiveProp(writable: true)]
    public string $address = '';

    #[LiveProp(writable: true)]
    public string $description = '';

    #[LiveProp]
    public ?int $selectedId = null;

    #[LiveProp]
    public string $original = '';

    #[LiveProp]
    public bool $removing = false;

    #[LiveProp]
    public bool $useCurrentIp = false;

    public ?string $error = null;
    public ?string $notice = null;

    public function __construct(
        private readonly AllowedIpRepository $entries,
        private readonly AllowedIpManager $manager,
        private readonly RequestStack $requests,
    ) {
    }

    /** @return list<AllowedIp> */
    public function getEntries(): array
    {
        return $this->entries->findBy([], ['address' => 'ASC']);
    }

    public function getCurrentIp(): ?string
    {
        return $this->requests->getMainRequest()?->getClientIp();
    }

    #[LiveAction]
    public function addCurrentIp(): void
    {
        $this->cancel();
        $this->useCurrentIp = true;
    }

    #[LiveAction]
    public function edit(#[LiveArg] int $id): void
    {
        $this->cancel();
        $entry = $this->entries->find($id);
        if (!$entry instanceof AllowedIp) {
            $this->error = 'This entry no longer exists.';

            return;
        }

        $this->selectedId = $id;
        $this->original = $this->address = $entry->getAddress();
        $this->description = $entry->getDescription() ?? '';
    }

    #[LiveAction]
    public function requestRemoval(#[LiveArg] int $id): void
    {
        $this->edit($id);
        $this->removing = null !== $this->selectedId;
    }

    #[LiveAction]
    public function cancel(): void
    {
        $this->selectedId = null;
        $this->address = $this->description = $this->original = '';
        $this->removing = $this->useCurrentIp = false;
        $this->error = $this->notice = null;
    }

    #[LiveAction]
    public function save(): void
    {
        $ip = $this->getCurrentIp();
        if (null === $ip || $this->removing) {
            return;
        }

        try {
            if (null === $this->selectedId) {
                $this->manager->add($this->useCurrentIp ? $ip : $this->address, $this->description);
            } else {
                $this->manager->edit($this->selectedId, $this->original, $this->address, $this->description, $ip);
            }
        } catch (\InvalidArgumentException $exception) {
            $this->error = $exception->getMessage();

            return;
        }

        $this->cancel();
        $this->notice = 'Allowlist entry saved.';
        $this->emit('allowlistChanged', componentName: 'Admin:IpChecker');
    }

    #[LiveAction]
    public function confirmRemoval(): void
    {
        $ip = $this->getCurrentIp();
        if (null === $ip || !$this->removing || null === $this->selectedId) {
            return;
        }

        try {
            $this->manager->remove($this->selectedId, $this->original, $ip);
        } catch (\InvalidArgumentException $exception) {
            $this->error = $exception->getMessage();

            return;
        }

        $this->cancel();
        $this->notice = 'Allowlist entry removed.';
        $this->emit('allowlistChanged', componentName: 'Admin:IpChecker');
    }
}
