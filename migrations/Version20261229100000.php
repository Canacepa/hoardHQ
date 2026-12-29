<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sharing collections: secret links and email invitations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE collection_invitation (id INT AUTO_INCREMENT NOT NULL, token_hash VARCHAR(64) NOT NULL, role VARCHAR(16) NOT NULL, expires_at DATETIME NOT NULL, email VARCHAR(255) NOT NULL, collection_id INT NOT NULL, UNIQUE INDEX UNIQ_52874966B3BC57DA (token_hash), UNIQUE INDEX UNIQ_INVITATION_EMAIL (collection_id, email), INDEX IDX_52874966514956FD (collection_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE collection_invitation ADD CONSTRAINT FK_52874966514956FD FOREIGN KEY (collection_id) REFERENCES collections (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE collections ADD share_token VARCHAR(32) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_D325D3EED6594DD6 ON collections (share_token)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE collection_invitation');
        $this->addSql('DROP INDEX UNIQ_D325D3EED6594DD6 ON collections');
        $this->addSql('ALTER TABLE collections DROP share_token');
    }
}
