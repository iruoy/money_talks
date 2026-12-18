<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218235400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store both exchange rate quotes for each currency pair and publication instant.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE exchange_rate (
                currency_pair_id INT NOT NULL REFERENCES currency_pair (id),
                published_at TIMESTAMPTZ NOT NULL,
                retrieved_at TIMESTAMPTZ NOT NULL,
                first_to_second NUMERIC NOT NULL CHECK (first_to_second > 0 AND first_to_second < 'Infinity'),
                second_to_first NUMERIC NOT NULL CHECK (second_to_first > 0 AND second_to_first < 'Infinity'),
                PRIMARY KEY (currency_pair_id, published_at)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE exchange_rate');
    }
}
