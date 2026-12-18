<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Currency;
use App\Entity\CurrencyPair;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CurrencyPersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testDoctrinePersistsAndReloadsTheCanonicalPair(): void
    {
        $eur = new Currency('EUR', 'Euro');
        $usd = new Currency('USD', 'US Dollar');
        $pair = new CurrencyPair($usd, $eur);

        $this->entityManager->persist($eur);
        $this->entityManager->persist($usd);
        $this->entityManager->persist($pair);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $storedPair = $this->entityManager->find(CurrencyPair::class, $pair->getId());

        $this->assertInstanceOf(CurrencyPair::class, $storedPair);
        $this->assertSame('EUR', $storedPair->getFirstCurrency()->getCode());
        $this->assertSame('Euro', $storedPair->getFirstCurrency()->getName());
        $this->assertSame('USD', $storedPair->getSecondCurrency()->getCode());
        $this->assertSame('US Dollar', $storedPair->getSecondCurrency()->getName());
    }

    #[DataProvider('invalidPairs')]
    public function testDatabaseRejectsInvalidPairs(string $firstCode, string $secondCode, string $sqlState): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->insert('currency', ['code' => 'EUR', 'name' => 'Euro']);
        $connection->insert('currency', ['code' => 'USD', 'name' => 'US Dollar']);
        $connection->insert('currency_pair', ['first_currency_code' => 'EUR', 'second_currency_code' => 'USD']);

        try {
            $connection->insert('currency_pair', ['first_currency_code' => $firstCode, 'second_currency_code' => $secondCode]);
        } catch (DriverException $exception) {
            $this->assertSame($sqlState, $exception->getSQLState());

            return;
        }

        self::fail('The database accepted an invalid currency pair.');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidPairs(): iterable
    {
        yield 'duplicate pair' => ['EUR', 'USD', '23505'];
        yield 'reverse order' => ['USD', 'EUR', '23514'];
        yield 'identical codes' => ['EUR', 'EUR', '23514'];
        yield 'unknown currency' => ['EUR', 'JPY', '23503'];
    }
}
