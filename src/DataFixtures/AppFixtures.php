<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Security\AccountManager;
use App\Security\AllowedIpManager;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

final class AppFixtures extends Fixture
{
    public function __construct(
        private readonly AllowedIpManager $allowedIps,
        private readonly AccountManager $accounts,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        $this->allowedIps->add('127.0.0.1');
        $this->allowedIps->add('::1');
        $this->accounts->create('admin', 'password', admin: true);
    }
}
