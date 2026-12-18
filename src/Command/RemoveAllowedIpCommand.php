<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\AllowedIp;
use App\Repository\AllowedIpRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:allowed-ip:remove', description: 'Remove an address or CIDR range from the IP allowlist')]
final class RemoveAllowedIpCommand extends Command
{
    public function __construct(private readonly AllowedIpRepository $repository, private readonly EntityManagerInterface $entityManager)
    {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('IPv4 or IPv6 address, optionally with a CIDR prefix')] string $address,
    ): int {
        try {
            $allowedIp = $this->repository->findByAddress($address);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if (!$allowedIp instanceof AllowedIp) {
            $io->error('The address is not in the allowlist.');

            return Command::FAILURE;
        }

        $address = $allowedIp->getAddress();
        $this->entityManager->remove($allowedIp);
        $this->entityManager->flush();
        $io->success(sprintf('Removed %s from the allowlist.', $address));

        if (0 === $this->repository->count()) {
            $io->warning('The IP allowlist is now empty. All application requests will receive HTTP 403.');
        }

        return Command::SUCCESS;
    }
}
