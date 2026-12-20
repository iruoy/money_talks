<?php

declare(strict_types=1);

namespace App\Security;

final class RecoveryEmail
{
    public const int MAX_LENGTH = 254;

    public static function normalize(string $email): string
    {
        $email = strtolower(trim($email, " \t\r\n"));

        // HTML email inputs cannot submit quoted local parts or address literals.
        if (\strlen($email) > self::MAX_LENGTH || str_contains($email, '"') || str_contains($email, '[') || false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Enter a valid recovery email address.');
        }

        return $email;
    }
}
