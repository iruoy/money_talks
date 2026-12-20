<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Entity\AllowedIp;
use App\Repository\AllowedIpRepository;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('Admin:IpChecker')]
final class IpChecker
{
    use DefaultActionTrait;

    #[LiveProp(writable: true)]
    public string $address = '';

    public function __construct(private readonly AllowedIpRepository $entries)
    {
    }

    public function isValid(): bool
    {
        return false !== filter_var(trim($this->address), \FILTER_VALIDATE_IP);
    }

    #[LiveListener('allowlistChanged')]
    public function refreshMatches(): void
    {
        // Rendering rechecks the current input against the updated rules.
    }

    /** @return list<AllowedIp> */
    public function getMatches(): array
    {
        if (!$this->isValid()) {
            return [];
        }

        $address = trim($this->address);

        return array_values(array_filter(
            $this->entries->findBy([], ['address' => 'ASC']),
            static fn (AllowedIp $entry): bool => IpUtils::checkIp($address, $entry->getAddress()),
        ));
    }
}
