<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\AccountManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:revoke-admin', description: 'Revoke administrator privileges after confirmation')]
final class RevokeAdminCommand extends Command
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

        $confirmation = new ConfirmationQuestion(sprintf('Revoke administrator privileges for "%s"?', OutputFormatter::escape($username)), false, '/^y(?:es)?$/iD');
        if (true !== $io->askQuestion($confirmation)) {
            $io->warning('Revocation cancelled.');

            return Command::FAILURE;
        }

        try {
            $this->accounts->setAdministrator($user, false);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success('Administrator privileges revoked.');

        return Command::SUCCESS;
    }
}
