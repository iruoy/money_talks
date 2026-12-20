<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add an optional, unique recovery email address to users.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD email VARCHAR(254) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_user_email ON "user" (email)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_user_email');
        $this->addSql('ALTER TABLE "user" DROP email');
    }
}
