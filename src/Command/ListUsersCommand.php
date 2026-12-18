<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:list', description: 'List usernames')]
final class ListUsersCommand extends Command
{
    public function __construct(private readonly UserRepository $repository)
    {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io, OutputInterface $output): int
    {
        $users = $this->repository->findBy([], ['username' => 'ASC']);
        if ([] === $users) {
            $io->note('No user accounts found.');
        } else {
            foreach ($users as $user) {
                $output->writeln($user->getUserIdentifier(), OutputInterface::OUTPUT_RAW);
            }
        }

        return Command::SUCCESS;
    }
}
