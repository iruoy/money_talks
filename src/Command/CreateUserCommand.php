<?php

declare(strict_types=1);

namespace App\Command;

use App\Security\AccountManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:create', description: 'Create a user account')]
final class CreateUserCommand extends Command
{
    public function __construct(
        private readonly AccountManager $accounts,
        private readonly UserPasswordPrompt $passwordPrompt,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        InputInterface $input,
        #[Argument('Username for the new account')] string $username,
        #[Option('Recovery email address for the new account')] ?string $email = null,
        #[Option('Grant administrator privileges')] bool $admin = false,
    ): int {
        try {
            $this->accounts->validateIdentity($username, $email);
            $password = $this->passwordPrompt->askNewPassword($io, $input);
            if (null === $password) {
                return Command::FAILURE;
            }

            $this->accounts->create($username, $password, $email, $admin);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success($admin ? 'Administrator account created.' : 'User account created.');

        return Command::SUCCESS;
    }
}
