<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class AdminUsersTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private EntityManagerInterface $manager;
    private TestLiveComponent $live;
    private User $admin;

    protected function setUp(): void
    {
        $client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.68']);
        $client->disableReboot();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->manager->getConnection()->beginTransaction();
        $this->admin = (new User())->setUsername('admin68')->setPassword('never-show-this-hash')->setRoles(['ROLE_ADMIN']);
        $this->manager->persist($this->admin);
        $this->manager->persist(new AllowedIp('192.0.2.68'));
        $this->manager->flush();
        $this->live = $this->createLiveComponent('Admin:Users', client: $client)->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        if (isset($this->manager) && $this->manager->getConnection()->isTransactionActive()) {
            $this->manager->getConnection()->rollBack();
        }
        parent::tearDown();
    }

    public function testSearchAndPagination(): void
    {
        for ($i = 0; $i < 11; ++$i) {
            $this->manager->persist((new User())->setUsername('member68_'.$i)->setPassword('unused'));
        }
        $this->manager->flush();
        $this->live->set('search', 'MEMBER68_');
        self::assertSelectorCount(10, 'tbody tr');
        $this->live->call('goTo', ['page' => 2]);
        self::assertSelectorCount(1, 'tbody tr');
        $this->live->set('search', 'admin68');
        self::assertSelectorTextContains('tbody', 'Administrator');
        self::assertStringNotContainsString('never-show-this-hash', (string) $this->live->render());
    }

    public function testCreateEditDelete(): void
    {
        $users = self::getContainer()->get(UserRepository::class);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->live->call('create');
        self::assertSelectorExists('[data-controller~="admin-users"][data-controller~="live"] form[method="post"] input[name="password"]');
        $fields = ['username' => 'member68', 'password' => 'new-user-secret', 'active' => '1', 'email' => 'Member68@example.com'];
        $this->live->call('save', ['fields' => $fields]);
        self::assertSelectorTextContains('[role="alert"]', 'CSRF');
        self::assertStringNotContainsString('new-user-secret', (string) $this->live->render());
        $this->submit($fields);
        self::assertSelectorTextContains('tbody', 'member68@example.com');
        $user = $users->findOneBy(['username' => 'member68']);
        self::assertInstanceOf(User::class, $user);
        self::assertTrue($hasher->isPasswordValid($user, 'new-user-secret'));
        $id = $user->getId();
        $this->live->call('create');
        $this->submit(['username' => 'other68', 'email' => 'MEMBER68@example.com'] + $fields);
        self::assertSelectorTextContains('[role="alert"]', 'recovery email address is already in use');
        self::assertStringNotContainsString('new-user-secret', (string) $this->live->render());
        $this->live->call('edit', ['id' => $id]);
        self::assertStringNotContainsString((string) $user->getPassword(), (string) $this->live->render());
        $this->submit(['username' => 'renamed68', 'email' => '', 'password' => '', 'admin' => '1', 'confirm' => '1']);
        self::assertSelectorTextContains('tbody', 'Inactive');
        $renamed = $users->findOneBy(['username' => 'renamed68']);
        self::assertInstanceOf(User::class, $renamed);
        self::assertTrue($hasher->isPasswordValid($renamed, 'new-user-secret'));
        self::assertContains('ROLE_ADMIN', $renamed->getRoles());
        self::assertNull($renamed->getEmail());
        $this->live->call('edit', ['id' => $id]);
        $this->submit(['username' => 'renamed68', 'password' => 'changed-secret', 'active' => '1', 'confirm' => '1']);
        $updated = $users->findOneBy(['username' => 'renamed68']);
        self::assertInstanceOf(User::class, $updated);
        self::assertTrue($hasher->isPasswordValid($updated, 'changed-secret'));
        self::assertTrue($updated->isActive());
        self::assertNotContains('ROLE_ADMIN', $updated->getRoles());
        $this->live->call('confirmDelete', ['id' => $id]);
        $this->submit([]);
        self::assertSelectorTextContains('[role="alert"]', 'Confirm this action');
        $this->submit(['confirm' => '1']);
        self::assertSelectorTextNotContains('tbody', 'renamed68');
        self::assertNull($users->findOneBy(['username' => 'renamed68']));
    }

    public function testDuplicateAndAccessGuards(): void
    {
        $this->live->call('create');
        $this->submit(['username' => 'admin68', 'password' => 'not-in-state']);
        self::assertSelectorTextContains('[role="alert"]', 'already in use');
        self::assertStringNotContainsString('not-in-state', (string) $this->live->render());
        $this->live->call('edit', ['id' => $this->admin->getId()]);
        $fields = ['username' => 'admin68', 'confirm' => '1'];
        $this->submit($fields);
        self::assertSelectorTextContains('[role="alert"]', 'disable your own');
        $this->submit($fields + ['active' => '1']);
        self::assertSelectorTextContains('[role="alert"]', 'last active administrator');
        $this->live->call('confirmDelete', ['id' => $this->admin->getId()]);
        $this->submit(['confirm' => '1']);
        self::assertSelectorTextContains('[role="alert"]', 'delete your own');
    }

    /** @param array<string, string> $fields */
    private function submit(array $fields): void
    {
        $fields['_token'] = $this->live->render()->crawler()->filter('input[name="_token"]')->attr('value');
        $this->live->call('save', ['fields' => $fields]);
    }
}
