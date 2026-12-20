<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class AdminAllowedIpsTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private KernelBrowser $client;
    private Connection $connection;
    private TestLiveComponent $live;
    private AllowedIp $subnet;

    protected function setUp(): void
    {
        $this->client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.17']);
        $this->client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM allowed_ip');
        $admin = (new User())->setUsername('allowlist-admin')->setPassword('unused')->setRoles(['ROLE_ADMIN']);
        $manager->persist($admin);
        $this->subnet = new AllowedIp('192.0.2.0/24');
        $manager->persist($this->subnet);
        $manager->flush();
        $this->live = $this->createLiveComponent('Admin:AllowedIps', client: $this->client)->actingAs($admin);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testPageAndNormalizedCreateEditAndRemoval(): void
    {
        $this->client->request('GET', '/admin/allowed-ips');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h2:contains("IP allowlist")', 'IP allowlist');
        self::assertSelectorTextContains('code', '192.0.2.17');
        self::assertSelectorTextContains('tbody', '192.0.2.0/24');

        $this->live->set('address', '2001:DB8::1/64')->set('description', ' Office ')->call('save');
        self::assertSelectorTextContains('tbody', '2001:db8::/64');
        self::assertSelectorTextContains('tbody', 'Office');
        $id = $this->connection->fetchOne("SELECT id FROM allowed_ip WHERE description = 'Office'");
        $this->assertIsInt($id);
        $this->live->call('edit', ['id' => $id]);
        self::assertSelectorExists('#allowed-address[value="2001:db8::/64"]');
        $this->live->set('address', '192.0.2.70/24')->call('save');
        self::assertSelectorTextContains('[role="alert"]', 'already');
        $this->live->set('address', '2001:db8::2/128')->set('description', '')->call('save');
        self::assertSelectorNotExists('[role="alert"]');
        self::assertSelectorTextContains('tbody', '2001:db8::2');
        $this->assertNull($this->connection->fetchOne('SELECT description FROM allowed_ip WHERE id = ?', [$id]));

        $this->live->call('requestRemoval', ['id' => $id]);
        self::assertSelectorTextContains('tbody', '2001:db8::2');
        self::assertSelectorExists('button[data-live-action-param="confirmRemoval"]');
        $this->live->call('cancel')->call('confirmRemoval');
        self::assertSelectorTextContains('tbody', '2001:db8::2');
        $this->live->call('requestRemoval', ['id' => $id])->call('confirmRemoval');
        self::assertSelectorTextNotContains('tbody', '2001:db8::2');
    }

    public function testInvalidEntriesDoNotChangeTheAllowlist(): void
    {
        foreach (['bad', '192.0.2.1/33', '2001:db8::1/129', '192.0.2.8/24'] as $address) {
            $this->live->set('address', $address)->call('save');
            self::assertSelectorExists('[role="alert"]');
        }
        $this->live->set('address', '198.51.100.1')->set('description', str_repeat('a', 256))->call('save');
        self::assertSelectorTextContains('[role="alert"]', '255');
        $this->live->call('cancel');
        self::assertSelectorNotExists('[role="alert"]');
        $this->assertSame(['192.0.2.0/24'], $this->connection->fetchFirstColumn('SELECT address FROM allowed_ip'));
    }

    public function testEmptyAndNonMatchingResultsAreRejectedButNarrowingIsAllowed(): void
    {
        $args = ['id' => $this->subnet->getId()];
        $this->live->call('requestRemoval', $args)->call('confirmRemoval');
        self::assertSelectorTextContains('[role="alert"]', 'allows your current IP');
        $this->live->call('edit', $args)->set('address', '192.0.2.18')->call('save');
        self::assertSelectorTextContains('[role="alert"]', 'allows your current IP');
        self::assertSelectorTextContains('tbody', '192.0.2.0/24');
        $this->live->set('address', '192.0.2.17')->call('save');
        self::assertSelectorTextContains('tbody', '192.0.2.17');
        $this->live->call('addCurrentIp');
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.18');
        $this->live->call('save');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame(['192.0.2.17'], $this->connection->fetchFirstColumn('SELECT address FROM allowed_ip'));
    }

    public function testCurrentIpIsResolvedAgainAtSaveAndPermitsRemovingOverlappingSubnet(): void
    {
        $this->live->call('addCurrentIp')->set('address', '198.51.100.1');
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.21');
        $this->live->call('save');
        self::assertSelectorTextContains('tbody', '192.0.2.21');
        $this->live->call('requestRemoval', ['id' => $this->subnet->getId()])->call('confirmRemoval');
        $this->assertSame(['192.0.2.21'], $this->connection->fetchFirstColumn('SELECT address FROM allowed_ip'));
    }

    public function testRemovalRechecksCoverageAfterAnotherWriterChangesIt(): void
    {
        $this->live->call('addCurrentIp')->call('save')->call('requestRemoval', ['id' => $this->subnet->getId()]);
        $this->connection->executeStatement("UPDATE allowed_ip SET address = '198.51.100.1' WHERE address = '192.0.2.17'");
        $this->live->call('confirmRemoval');
        self::assertSelectorTextContains('[role="alert"]', 'allows your current IP');
        self::assertSelectorTextContains('tbody', '192.0.2.0/24');
    }
}
