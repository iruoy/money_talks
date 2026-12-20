<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\AccountManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:change-email', description: 'Set the recovery email address of a user account')]
final class ChangeUserEmailCommand extends Command
{
    public function __construct(private readonly UserRepository $repository, private readonly AccountManager $accounts)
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
            $this->accounts->changeEmail($user, $email);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success('Recovery email address updated.');

        return Command::SUCCESS;
    }
}
