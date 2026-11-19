<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261119000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Table global_pre_stock : état des pièces publiées sur le Portail Global PRE';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE global_pre_stock (external_id INT NOT NULL, pre_reference VARCHAR(12) DEFAULT NULL, pre_vehicle_id VARCHAR(20) DEFAULT NULL, status VARCHAR(20) NOT NULL, message VARCHAR(255) DEFAULT NULL, updated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX idx_global_pre_stock_status (status), PRIMARY KEY(external_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE global_pre_stock');
    }
}
