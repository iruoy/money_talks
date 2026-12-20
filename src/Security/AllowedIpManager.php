<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\AllowedIp;
use App\Repository\AllowedIpRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\IpUtils;

final readonly class AllowedIpManager
{
    public function __construct(
        private AllowedIpRepository $entries,
        private EntityManagerInterface $manager,
    ) {
    }

    public function add(string $address, ?string $description = null): AllowedIp
    {
        $entry = new AllowedIp($address, $description);
        $this->write(function () use ($entry): void {
            $this->checkDuplicate($entry->getAddress());
            $this->manager->persist($entry);
        });

        return $entry;
    }

    public function edit(int $id, string $original, string $address, string $description, string $clientIp): void
    {
        $this->write(function () use ($id, $original, $address, $description, $clientIp): void {
            $entry = $this->requireEntry($id, $original);
            $address = AllowedIp::normalize($address);
            if ($original !== $address) {
                $this->checkDuplicate($address);
            }

            $this->checkAccess($clientIp, $original, $address);
            $entry->update($address, $description);
        });
    }

    public function remove(int $id, string $original, string $clientIp): void
    {
        $this->write(function () use ($id, $original, $clientIp): void {
            $entry = $this->requireEntry($id, $original);
            $this->checkAccess($clientIp, $original);
            $this->manager->remove($entry);
        });
    }

    /** @param \Closure(): void $change */
    private function write(\Closure $change): void
    {
        $this->manager->getConnection()->transactional(function (Connection $connection) use ($change): void {
            // Serialize writers before reading the allowlist. Regular request checks can still read it.
            $connection->executeStatement('LOCK TABLE allowed_ip IN SHARE ROW EXCLUSIVE MODE');
            $change();
            $this->manager->flush();
        });
    }

    private function requireEntry(int $id, string $original): AllowedIp
    {
        $entry = $this->entries->findByAddress($original);
        if ($entry?->getId() !== $id) {
            throw new \InvalidArgumentException('This entry changed or was removed. Select it again.');
        }

        return $entry;
    }

    private function checkDuplicate(string $address): void
    {
        if ($this->entries->findByAddress($address) instanceof AllowedIp) {
            throw new \InvalidArgumentException('The address is already in the allowlist.');
        }
    }

    private function checkAccess(string $clientIp, string $original, ?string $replacement = null): void
    {
        $addresses = array_diff($this->entries->findAllAddresses(), [$original]);
        if (null !== $replacement) {
            $addresses[] = $replacement;
        }

        if ([] === $addresses || !IpUtils::checkIp($clientIp, $addresses)) {
            throw new \InvalidArgumentException('Keep at least one entry that allows your current IP address.');
        }
    }
}
