<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow a description on each IP allowlist entry.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE allowed_ip ADD description VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE allowed_ip DROP description');
    }
}
