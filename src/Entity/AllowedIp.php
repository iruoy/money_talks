<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AllowedIpRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AllowedIpRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_allowed_ip_address', fields: ['address'])]
class AllowedIp
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 49)]
    private string $address;

    #[ORM\Column(nullable: true)]
    private ?string $description;

    public function __construct(string $address, ?string $description = null)
    {
        $this->update($address, $description);
    }

    public function update(string $address, ?string $description): void
    {
        $description = trim($description ?? '');
        if (mb_strlen($description) > 255 || str_contains($description, "\0")) {
            throw new \InvalidArgumentException('Enter a description of up to 255 characters without null bytes.');
        }

        $this->address = self::normalize($address);
        $this->description = '' === $description ? null : $description;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAddress(): string
    {
        return $this->address;
    }

    public static function normalize(string $input): string
    {
        $parts = explode('/', trim($input, " \t\r\n"), 2);
        $address = $parts[0];
        $prefix = $parts[1] ?? null;

        if (false === filter_var($address, \FILTER_VALIDATE_IP) || false === ($packed = inet_pton($address))) {
            throw new \InvalidArgumentException('Expected an IPv4 or IPv6 address, optionally with a CIDR prefix.');
        }

        $size = \strlen($packed);
        $maxPrefix = $size * 8;

        if (null !== $prefix && (!ctype_digit($prefix) || (int) $prefix > $maxPrefix)) {
            throw new \InvalidArgumentException(\sprintf('The CIDR prefix must be an integer from 0 to %d.', $maxPrefix));
        }

        $bits = null === $prefix ? $maxPrefix : (int) $prefix;
        if ($bits < $maxPrefix) {
            $wholeBytes = intdiv($bits, 8);
            $network = substr($packed, 0, $wholeBytes);
            $remainingBits = $bits % 8;
            if (0 !== $remainingBits) {
                $network .= \chr(\ord($packed[$wholeBytes]) & (0xFF << (8 - $remainingBits)));
            }

            $packed = str_pad($network, $size, "\0");
        }

        $normalized = inet_ntop($packed);
        if (false === $normalized) {
            throw new \LogicException('The packed IP address could not be formatted.');
        }

        return $maxPrefix === $bits ? $normalized : $normalized.'/'.$bits;
    }
}
