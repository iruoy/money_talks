<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures;

use App\Repository\AllowedIpRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AppFixturesTest extends WebTestCase
{
    public function testLocalAdministratorCanSignInAfterLoadingFixtures(): void
    {
        $client = self::createClient(server: ['REMOTE_ADDR' => '127.0.0.1']);
        $client->disableReboot();
        $container = self::getContainer();
        $connection = $container->get(EntityManagerInterface::class)->getConnection();
        $connection->beginTransaction();

        try {
            $this->assertCommandIsSuccessful(self::runCommand('doctrine:fixtures:load', interactive: false));
            $this->assertEqualsCanonicalizing(['127.0.0.1', '::1'], $container->get(AllowedIpRepository::class)->findAllAddresses());

            $client->request('GET', '/login');
            $client->submitForm('Sign in', ['_username' => 'admin', '_password' => 'password']);
            self::assertResponseRedirects('/');
            $client->request('GET', '/admin');
            self::assertResponseIsSuccessful();
        } finally {
            $connection->rollBack();
        }
    }
}
