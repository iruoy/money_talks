<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\AllowedIp;
use App\Repository\AllowedIpRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AllowedIpRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private AllowedIpRepository $repository;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->repository = $container->get(AllowedIpRepository::class);
        $this->connection = $this->entityManager->getConnection();
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testFindsCanonicalAddressesAfterPersisting(): void
    {
        $allowedIp = new AllowedIp('2001:0DB8:3478::42/48');
        $this->entityManager->persist($allowedIp);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $stored = $this->repository->findByAddress('2001:db8:3478::99/48');
        $this->assertInstanceOf(AllowedIp::class, $stored);
        $this->assertSame($allowedIp->getId(), $stored->getId());
        $this->assertSame('2001:db8:3478::/48', $stored->getAddress());
        $this->assertContains('2001:db8:3478::/48', $this->repository->findAllAddresses());
    }

    public function testDatabaseRejectsEquivalentNetworks(): void
    {
        $this->entityManager->persist(new AllowedIp('198.51.100.51/24'));
        $this->entityManager->flush();

        $this->entityManager->persist(new AllowedIp('198.51.100.0/24'));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->entityManager->flush();
    }
}
