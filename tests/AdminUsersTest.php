<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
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
        $client->catchExceptions(true);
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
        self::assertSelectorTextSame('nav[aria-label="User pages"] [role="status"]', 'Page 1 of 2');
        $this->live->call('goToPage', ['page' => 2]);
        self::assertSelectorCount(1, 'tbody tr');
        $id = $this->live->render()->crawler()->filter('button[data-live-action-param="confirmDelete"]')->attr('data-live-id-param');
        $this->live->call('confirmDelete', ['id' => (int) $id]);
        $this->submit(['confirm' => '1']);
        self::assertSelectorCount(10, 'tbody tr');
        self::assertSelectorNotExists('nav[aria-label="User pages"]');
        $this->live->set('search', 'admin68');
        self::assertSelectorTextContains('tbody', 'Administrator');
        $this->assertStringNotContainsString('never-show-this-hash', (string) $this->live->render());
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
        $this->assertStringNotContainsString('new-user-secret', (string) $this->live->render());
        $this->submit($fields);
        self::assertSelectorTextContains('tbody', 'member68@example.com');
        $user = $users->findOneBy(['username' => 'member68']);
        $this->assertInstanceOf(User::class, $user);
        $this->assertTrue($hasher->isPasswordValid($user, 'new-user-secret'));
        $id = $user->getId();
        $this->live->call('create');
        $this->submit(['username' => 'other68', 'email' => 'MEMBER68@example.com'] + $fields);
        self::assertSelectorTextContains('[role="alert"]', 'recovery email address is already in use');
        $this->assertStringNotContainsString('new-user-secret', (string) $this->live->render());
        $this->live->call('edit', ['id' => $id]);
        self::assertSelectorNotExists('input[name="confirm"]');
        $this->assertStringNotContainsString((string) $user->getPassword(), (string) $this->live->render());
        $this->submit(['username' => 'renamed68', 'email' => '', 'password' => '', 'admin' => '1']);
        self::assertSelectorTextContains('tbody', 'Inactive');
        $renamed = $users->findOneBy(['username' => 'renamed68']);
        $this->assertInstanceOf(User::class, $renamed);
        $this->assertTrue($hasher->isPasswordValid($renamed, 'new-user-secret'));
        $this->assertContains('ROLE_ADMIN', $renamed->getRoles());
        $this->assertNull($renamed->getEmail());
        $this->live->call('edit', ['id' => $id]);
        $this->submit(['username' => 'renamed68', 'password' => 'changed-secret', 'active' => '1']);
        $updated = $users->findOneBy(['username' => 'renamed68']);
        $this->assertInstanceOf(User::class, $updated);
        $this->assertTrue($hasher->isPasswordValid($updated, 'changed-secret'));
        $this->assertTrue($updated->isActive());
        $this->assertNotContains('ROLE_ADMIN', $updated->getRoles());
        $this->live->call('confirmDelete', ['id' => $id]);
        self::assertSelectorExists('input[name="confirm"][required]');
        $this->submit([]);
        self::assertSelectorTextContains('[role="alert"]', 'Confirm this action');
        $this->submit(['confirm' => '1']);
        self::assertSelectorTextNotContains('tbody', 'renamed68');
        $this->assertNull($users->findOneBy(['username' => 'renamed68']));
    }

    public function testDuplicateAndAccessGuards(): void
    {
        $this->live->call('create');
        $this->submit(['username' => 'admin68', 'password' => 'not-in-state']);
        self::assertSelectorTextContains('[role="alert"]', 'already in use');
        $this->assertStringNotContainsString('not-in-state', (string) $this->live->render());
        $this->live->call('edit', ['id' => $this->admin->getId()]);
        $fields = ['username' => 'admin68'];
        $this->submit($fields);
        self::assertSelectorTextContains('[role="alert"]', 'disable your own');
        $this->submit($fields + ['active' => '1']);
        self::assertSelectorTextContains('[role="alert"]', 'last active administrator');
        $this->live->call('confirmDelete', ['id' => $this->admin->getId()]);
        $this->submit(['confirm' => '1']);
        self::assertSelectorTextContains('[role="alert"]', 'delete your own');
        $this->manager->clear();
        $admin = $this->manager->find(User::class, $this->admin->getId());
        $this->assertInstanceOf(User::class, $admin);
        $this->assertTrue($admin->isActive());
        $this->assertContains('ROLE_ADMIN', $admin->getRoles());
    }

    #[TestWith(['roles', '[]'], 'administrator role revoked')]
    #[TestWith(['active', 'false'], 'account disabled')]
    public function testLossOfAccessBlocksAnOpenForm(string $column, string $value): void
    {
        $this->live->call('create');
        $this->manager->getConnection()->update('"user"', [$column => $value], ['id' => $this->admin->getId()]);
        $this->submit(['username' => 'new-admin', 'password' => 'unused', 'admin' => '1', 'active' => '1']);
        self::assertResponseRedirects('/login');
        $this->assertNull($this->manager->getRepository(User::class)->findOneBy(['username' => 'new-admin']));
    }

    public function testDeleteRequiresATokenForThatAccountAndOperation(): void
    {
        $member = (new User())->setUsername('delete-target')->setPassword('unused');
        $this->manager->persist($member);
        $this->manager->flush();
        $target = ['id' => $member->getId()];
        $this->live->call('edit', $target);
        $editToken = $this->formToken();
        $this->live->call('confirmDelete', ['id' => $this->admin->getId()]);
        $otherToken = $this->formToken();
        $this->live->call('confirmDelete', $target);
        foreach ([$editToken, $otherToken] as $token) {
            $this->live->call('save', ['fields' => ['_token' => $token, 'confirm' => '1']]);
            self::assertSelectorTextContains('[role="alert"]', 'CSRF');
        }
        $this->manager->clear();
        $this->assertInstanceOf(User::class, $this->manager->find(User::class, $member->getId()));
    }

    private function formToken(): string
    {
        $token = $this->live->render()->crawler()->filter('input[name="_token"]')->attr('value');
        $this->assertNotNull($token);

        return $token;
    }

    /** @param array<string, string> $fields */
    private function submit(array $fields): void
    {
        $fields['_token'] = $this->formToken();
        $this->live->call('save', ['fields' => $fields]);
    }
}
