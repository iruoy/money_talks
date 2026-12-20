<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\RecoveryEmail;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:change-email', description: 'Set the recovery email address of a user account')]
final class ChangeUserEmailCommand extends Command
{
    public function __construct(private readonly UserRepository $repository, private readonly EntityManagerInterface $entityManager)
    {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Username of the account')] string $username,
        #[Argument('New recovery email address')] string $email,
    ): int {
        $user = $this->repository->findOneBy(['username' => $username]);
        if (!$user instanceof User) {
            $io->error('User account not found.');

            return Command::FAILURE;
        }

        try {
            $email = RecoveryEmail::normalize($email);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $owner = $this->repository->findOneByEmail($email);
        if ($owner instanceof User && $owner !== $user) {
            $io->error('The recovery email address is already in use.');

            return Command::FAILURE;
        }

        $user->setEmail($email);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            $io->error('The recovery email address is already in use.');

            return Command::FAILURE;
        }

        $io->success('Recovery email address updated.');

        return Command::SUCCESS;
    }
}
