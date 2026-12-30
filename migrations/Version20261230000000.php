<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preferred language for book series';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE `user` ADD book_language VARCHAR(2) DEFAULT 'en' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` DROP book_language');
    }
}
