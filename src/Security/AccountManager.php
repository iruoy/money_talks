<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Exception\InvalidPasswordException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class AccountManager
{
    public function __construct(
        private UserRepository $users,
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $hasher,
    ) {
    }

    public function validateIdentity(string $username, ?string $email, ?User $user = null): void
    {
        if ('' === $username || trim($username) !== $username || mb_strlen($username, 'UTF-8') > 180 || 0 !== preg_match('/\p{C}/u', $username)) {
            throw new \InvalidArgumentException('Enter a username of up to 180 characters without surrounding whitespace or control characters.');
        }

        $owner = $this->users->findOneBy(['username' => $username]);
        if ($owner instanceof User && $owner !== $user) {
            throw new \InvalidArgumentException('The username is already in use.');
        }

        $this->validateEmail($email, $user);
    }

    public function create(string $username, #[\SensitiveParameter] string $password, ?string $email = null, bool $admin = false, bool $active = true): User
    {
        $this->validateIdentity($username, $email);
        $user = (new User())->setUsername($username)->setEmail($email)->setActive($active);
        $this->assignAdminRole($user, $admin);
        $user->setPassword($this->hashPassword($user, $password));
        $this->entityManager->persist($user);
        $this->save();

        return $user;
    }

    public function edit(User $user, User $actor, string $username, ?string $email, bool $admin, bool $active, #[\SensitiveParameter] ?string $password = null): void
    {
        if (!$active && $actor->getId() === $user->getId()) {
            throw new \InvalidArgumentException('You cannot disable your own account.');
        }

        $hash = null === $password ? null : $this->hashPassword($user, $password);
        $this->updateAccess($user, !$active || !$admin, function () use ($user, $username, $email, $admin, $active, $hash): void {
            $this->validateIdentity($username, $email, $user);
            $user->setUsername($username)->setEmail($email)->setActive($active);
            $this->assignAdminRole($user, $admin);
            if (null !== $hash) {
                $user->setPassword($hash);
            }
        });
    }

    public function changeEmail(User $user, ?string $email): void
    {
        $this->validateEmail($email, $user);
        $user->setEmail($email);
        $this->save();
    }

    public function changePassword(User $user, #[\SensitiveParameter] string $password): void
    {
        $user->setPassword($this->hashPassword($user, $password));
        $this->save();
    }

    public function setAdministrator(User $user, bool $admin): void
    {
        $this->updateAccess($user, !$admin, fn () => $this->assignAdminRole($user, $admin));
    }

    public function delete(User $user, ?User $actor): void
    {
        if ($actor instanceof User && $actor->getId() === $user->getId()) {
            throw new \InvalidArgumentException('You cannot delete your own account.');
        }

        $this->updateAccess($user, true, fn () => $this->entityManager->remove($user));
    }

    private function validateEmail(?string $email, ?User $user): void
    {
        if (null !== $email) {
            $owner = $this->users->findOneByEmail(RecoveryEmail::normalize($email));
            if ($owner instanceof User && $owner !== $user) {
                throw new \InvalidArgumentException('The recovery email address is already in use.');
            }
        }
    }

    private function hashPassword(User $user, #[\SensitiveParameter] string $password): string
    {
        if ('' === $password) {
            throw new \InvalidArgumentException('The password must not be empty.');
        }

        try {
            return $this->hasher->hashPassword($user, $password);
        } catch (InvalidPasswordException) {
            throw new \InvalidArgumentException('The password is too long.');
        }
    }

    private function assignAdminRole(User $user, bool $admin): void
    {
        $roles = array_values(array_diff($user->getRoles(), ['ROLE_ADMIN', 'ROLE_USER']));
        if ($admin) {
            $roles[] = 'ROLE_ADMIN';
        }
        $user->setRoles($roles);
    }

    /**
     * @param \Closure(): void $update
     */
    private function updateAccess(User $user, bool $removingAccess, \Closure $update): void
    {
        $this->entityManager->getConnection()->transactional(function (Connection $connection) use ($user, $removingAccess, $update): void {
            // Lock in a fixed order so concurrent removals cannot each count the other administrator.
            $ids = $connection->fetchFirstColumn(<<<'SQL'
                SELECT id FROM "user"
                WHERE id = ? OR (active AND roles::jsonb @> '["ROLE_ADMIN"]')
                ORDER BY id FOR UPDATE
                SQL, [$user->getId()]);

            if (!in_array($user->getId(), $ids, true)) {
                throw new \InvalidArgumentException('User account not found.');
            }

            $this->entityManager->refresh($user);
            if ($removingAccess && 1 === count($ids) && $user->isActive() && in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                throw new \InvalidArgumentException('The last active administrator must keep administrator access.');
            }

            $update();
            $this->save();
        });
    }

    private function save(): void
    {
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new \InvalidArgumentException('The username or recovery email address is already in use.');
        }
    }
}
