<?php

declare(strict_types=1);

namespace App\Command;

use App\Security\AllowedIpManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:allowed-ip:add', description: 'Add an address or CIDR range to the IP allowlist')]
final class AddAllowedIpCommand extends Command
{
    public function __construct(private readonly AllowedIpManager $manager)
    {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('IPv4 or IPv6 address, optionally with a CIDR prefix')] string $address,
    ): int {
        try {
            $allowedIp = $this->manager->add($address);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('Added %s to the allowlist.', $allowedIp->getAddress()));

        return Command::SUCCESS;
    }
}
