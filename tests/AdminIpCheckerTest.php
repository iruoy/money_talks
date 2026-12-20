<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class AdminIpCheckerTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private Connection $connection;

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    public function testCheckerValidatesAndMatchesAllSubnetBoundariesWithoutWrites(): void
    {
        $client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.17']);
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM allowed_ip');
        $admin = (new User())->setUsername('checker-admin')->setPassword('unused')->setRoles(['ROLE_ADMIN']);
        $manager->persist($admin);
        foreach ([
            ['192.0.2.0/24', 'IPv4 subnet'],
            ['192.0.2.255', 'Last address'],
            ['2001:db8::/126', 'IPv6 subnet'],
            ['2001:db8::3', 'IPv6 last'],
        ] as [$address, $description]) {
            $manager->persist(new AllowedIp($address, $description));
        }
        $manager->flush();
        $before = $this->connection->fetchAllAssociative('SELECT * FROM allowed_ip ORDER BY address');
        $client->loginUser($admin);
        $client->request('GET', '/admin/allowed-ips');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#check-ip-address');

        $live = $this->createLiveComponent('Admin:IpChecker', client: $client)->actingAs($admin);
        $live->render();
        self::assertSelectorTextContains('p', 'Enter an IP address');
        foreach (['bad', '192.0.2.1/24', '2001:db8::/126'] as $invalid) {
            $live->set('address', $invalid)->render();
            self::assertSelectorTextContains('[role="alert"]', 'valid individual');
        }
        foreach (['192.0.2.0', '192.0.2.255', '2001:db8::', '2001:db8::3'] as $permitted) {
            $live->set('address', $permitted)->render();
            self::assertSelectorTextContains('[role="status"]', 'Permitted');
        }
        self::assertSelectorTextContains('ul', 'IPv6 subnet');
        self::assertSelectorTextContains('ul', 'IPv6 last');
        $live->set('address', '192.0.2.255')->render();
        self::assertSelectorTextContains('ul', 'IPv4 subnet');
        self::assertSelectorTextContains('ul', 'Last address');
        foreach (['192.0.1.255', '192.0.3.0', '2001:db8::4'] as $denied) {
            $live->set('address', $denied)->render();
            self::assertSelectorTextContains('[role="alert"]', 'Denied');
            self::assertSelectorNotExists('ul');
        }
        $live->set('address', '')->render();
        self::assertSelectorTextContains('p', 'Enter an IP address');
        $this->assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM allowed_ip ORDER BY address'));

        $live->set('address', '192.0.3.0')->render();
        self::assertSelectorTextContains('[role="alert"]', 'Denied');
        $manager->persist(new AllowedIp('192.0.3.0/24'));
        $manager->flush();
        $live->emit('allowlistChanged')->render();
        self::assertSelectorTextContains('[role="status"]', 'Permitted');

        $editor = $this->createLiveComponent('Admin:AllowedIps', client: $client);
        $editor->set('address', '192.0.4.0/24')->call('save');
        $this->assertComponentEmitEvent($editor, 'allowlistChanged');
    }
}
