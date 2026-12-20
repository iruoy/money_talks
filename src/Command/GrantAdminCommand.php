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

#[AsCommand(name: 'app:user:grant-admin', description: 'Grant administrator privileges to a user account')]
final class GrantAdminCommand extends Command
{
    public function __construct(private readonly UserRepository $repository, private readonly AccountManager $accounts)
    {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io, #[Argument('Username of the account')] string $username): int
    {
        $user = $this->repository->findOneBy(['username' => $username]);
        if (!$user instanceof User) {
            $io->error('User account not found.');

            return Command::FAILURE;
        }

        try {
            $this->accounts->setAdministrator($user, true);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success('Administrator privileges granted.');

        return Command::SUCCESS;
    }
}
