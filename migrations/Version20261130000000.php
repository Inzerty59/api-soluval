<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'global_pre_stock.pre_reference : certaines références PRE dépassent 12 caractères';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE global_pre_stock MODIFY pre_reference VARCHAR(50) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE global_pre_stock MODIFY pre_reference VARCHAR(12) DEFAULT NULL');
    }
}
