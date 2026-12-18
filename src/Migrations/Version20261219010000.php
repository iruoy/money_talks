<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember which exchange rate directions still need a direct quote after a partial download.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE exchange_rate ADD first_direct BOOLEAN NOT NULL DEFAULT TRUE, ADD second_direct BOOLEAN NOT NULL DEFAULT TRUE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE exchange_rate DROP first_direct, DROP second_direct');
    }
}
