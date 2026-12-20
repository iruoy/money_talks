<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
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
        private readonly UserRepository $repository,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordPrompt $passwordPrompt,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        InputInterface $input,
        #[Argument('Username for the new account')] string $username,
        #[Option('Recovery email address for the new account')] ?string $email = null,
    ): int {
        if ('' === $username || trim($username) !== $username || mb_strlen($username, 'UTF-8') > 180 || 0 !== preg_match('/\p{C}/u', $username)) {
            $io->error('Enter a username of up to 180 characters without surrounding whitespace or control characters.');

            return Command::FAILURE;
        }

        if ($this->repository->findOneBy(['username' => $username]) instanceof User) {
            $io->error('The username is already in use.');

            return Command::FAILURE;
        }

        $user = (new User())->setUsername($username);
        try {
            $user->setEmail($email);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if (null !== $email && $this->repository->findOneByEmail($email) instanceof User) {
            $io->error('The recovery email address is already in use.');

            return Command::FAILURE;
        }

        $hash = $this->passwordPrompt->hashNewPassword($io, $input, $user);
        if (null === $hash) {
            return Command::FAILURE;
        }
        $user->setPassword($hash);

        try {
            $this->entityManager->persist($user);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            $io->error(null === $email ? 'The username is already in use.' : 'The username or recovery email address is already in use.');

            return Command::FAILURE;
        }

        $io->success('User account created.');

        return Command::SUCCESS;
    }
}
