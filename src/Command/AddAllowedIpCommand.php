<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\AllowedIp;
use App\Repository\AllowedIpRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:allowed-ip:add', description: 'Add an address or CIDR range to the IP allowlist')]
final class AddAllowedIpCommand extends Command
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
            $allowedIp = new AllowedIp($address);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if ($this->repository->findByAddress($address) instanceof AllowedIp) {
            $io->error('The address is already in the allowlist.');

            return Command::FAILURE;
        }

        try {
            $this->entityManager->persist($allowedIp);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            $io->error('The address is already in the allowlist.');

            return Command::FAILURE;
        }

        $io->success(sprintf('Added %s to the allowlist.', $allowedIp->getAddress()));

        return Command::SUCCESS;
    }
}
