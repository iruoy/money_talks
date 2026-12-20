<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

final readonly class UserPasswordPrompt
{
    public function askNewPassword(SymfonyStyle $io, InputInterface $input): ?string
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

        return $password;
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
