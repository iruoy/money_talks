<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\AllowedIpRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:allowed-ip:list', description: 'List the IP allowlist')]
final class ListAllowedIpCommand extends Command
{
    public function __construct(private readonly AllowedIpRepository $repository)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $addresses = $this->repository->findAllAddresses();
        if ([] === $addresses) {
            (new SymfonyStyle($input, $output))->note('The IP allowlist is empty.');
        } else {
            foreach ($addresses as $address) {
                $output->writeln($address);
            }
        }

        return Command::SUCCESS;
    }
}
