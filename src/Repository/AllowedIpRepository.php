<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AllowedIp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AllowedIp>
 */
final class AllowedIpRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AllowedIp::class);
    }

    public function findByAddress(string $address): ?AllowedIp
    {
        return $this->findOneBy(['address' => AllowedIp::normalize($address)]);
    }

    /**
     * @return list<string>
     */
    public function findAllAddresses(): array
    {
        $rows = $this->createQueryBuilder('ip')
            ->select('ip.address')
            ->orderBy('ip.address')
            ->getQuery()
            ->getResult();

        return array_column($rows, 'address');
    }
}
