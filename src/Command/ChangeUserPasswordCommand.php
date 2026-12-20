<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\AccountManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:change-password', description: 'Change the password of a user account')]
final class ChangeUserPasswordCommand extends Command
{
    public function __construct(
        private readonly UserRepository $repository,
        private readonly AccountManager $accounts,
        private readonly UserPasswordPrompt $passwordPrompt,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        InputInterface $input,
        #[Argument('Username of the account')] string $username,
    ): int {
        $user = $this->repository->findOneBy(['username' => $username]);
        if (!$user instanceof User) {
            $io->error('User account not found.');

            return Command::FAILURE;
        }

        $password = $this->passwordPrompt->askNewPassword($io, $input);
        if (null === $password) {
            return Command::FAILURE;
        }

        try {
            $this->accounts->changePassword($user, $password);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success('Password changed.');

        return Command::SUCCESS;
    }
}
