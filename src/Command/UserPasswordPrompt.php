<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Exception\InvalidPasswordException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class UserPasswordPrompt
{
    public function __construct(private UserPasswordHasherInterface $hasher)
    {
    }

    public function hashNewPassword(SymfonyStyle $io, InputInterface $input, User $user): ?string
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        if (!$input->isInteractive() || (null === $stream && !stream_isatty(\STDIN))) {
            $io->error('A terminal is required to enter the password.');

            return null;
        }

        try {
            $password = $this->askHidden($io, 'New password');
            if ('' === $password) {
                $io->error('The password must not be empty.');

                return null;
            }

            $confirmation = $this->askHidden($io, 'Confirm new password');
        } catch (\RuntimeException) {
            $io->error('Could not read the password securely.');

            return null;
        }

        if ($password !== $confirmation) {
            $io->error('The passwords do not match.');

            return null;
        }

        try {
            return $this->hasher->hashPassword($user, $password);
        } catch (InvalidPasswordException) {
            $io->error('The password is too long.');

            return null;
        }
    }

    private function askHidden(SymfonyStyle $io, string $prompt): string
    {
        $question = (new Question($prompt))
            ->setHidden(true)
            ->setHiddenFallback(false)
            ->setTrimmable(false);
        $answer = $io->askQuestion($question);

        return is_string($answer) ? rtrim($answer, "\r\n") : '';
    }
}
