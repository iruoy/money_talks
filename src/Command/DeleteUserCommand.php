<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:delete', description: 'Delete a user account after confirmation')]
final class DeleteUserCommand extends Command
{
    public function __construct(private readonly UserRepository $repository, private readonly EntityManagerInterface $entityManager)
    {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Username of the account to delete')] string $username,
    ): int {
        $user = $this->repository->findOneBy(['username' => $username]);
        if (!$user instanceof User) {
            $io->error('User account not found.');

            return Command::FAILURE;
        }

        $confirmation = new ConfirmationQuestion(sprintf('Delete user "%s"?', OutputFormatter::escape($username)), false, '/^y(?:es)?$/iD');
        if (true !== $io->askQuestion($confirmation)) {
            $io->warning('Deletion cancelled.');

            return Command::FAILURE;
        }

        $this->entityManager->remove($user);
        $this->entityManager->flush();
        $io->success('User account deleted.');

        return Command::SUCCESS;
    }
}
