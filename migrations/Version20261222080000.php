<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Initial schema for MariaDB 10.11 (the production target). CI applies it to a real MariaDB
 * and checks that it matches the Doctrine mapping exactly (doctrine:schema:validate).
 */
final class Version20261222080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Eventbrite connections, events, registrations, webhook receipts, Messenger queue';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration targets MariaDB/MySQL.');

        $this->addSql('CREATE TABLE account (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(180) NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE event (id INT AUTO_INCREMENT NOT NULL, eb_event_id VARCHAR(64) NOT NULL, title VARCHAR(255) NOT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, account_id INT NOT NULL, connection_id INT NOT NULL, UNIQUE INDEX uniq_event_per_connection (connection_id, eb_event_id), INDEX IDX_3BAE0AA79B6B5FBA (account_id), INDEX IDX_3BAE0AA7DD03F01 (connection_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE eventbrite_connection (id INT AUTO_INCREMENT NOT NULL, active TINYINT NOT NULL, last_sync_at DATETIME DEFAULT NULL, organization_id VARCHAR(64) NOT NULL, encrypted_token LONGTEXT NOT NULL, webhook_key_hash VARCHAR(64) NOT NULL, webhook_id VARCHAR(64) NOT NULL, connected_at DATETIME NOT NULL, account_id INT NOT NULL, UNIQUE INDEX uniq_eb_organization (organization_id), UNIQUE INDEX uniq_webhook_key_hash (webhook_key_hash), INDEX IDX_818444C19B6B5FBA (account_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE registration (id INT AUTO_INCREMENT NOT NULL, first_name VARCHAR(100) NOT NULL, last_name VARCHAR(100) NOT NULL, email VARCHAR(180) NOT NULL, status VARCHAR(255) NOT NULL, attendance VARCHAR(255) NOT NULL, attendance_source VARCHAR(255) DEFAULT NULL, attendance_set_by VARCHAR(180) DEFAULT NULL, attendance_set_at DATETIME DEFAULT NULL, review_flag VARCHAR(255) DEFAULT NULL, eb_attendee_id VARCHAR(64) NOT NULL, account_id INT NOT NULL, event_id INT NOT NULL, UNIQUE INDEX uniq_attendee_per_event (event_id, eb_attendee_id), INDEX IDX_62A8A7A79B6B5FBA (account_id), INDEX IDX_62A8A7A771F7E88B (event_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE webhook_receipt (id INT AUTO_INCREMENT NOT NULL, fingerprint VARCHAR(64) NOT NULL, received_at DATETIME NOT NULL, connection_id INT NOT NULL, INDEX idx_webhook_fingerprint (fingerprint, received_at), INDEX IDX_7D04E8DDDD03F01 (connection_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE messenger_messages (id BIGINT AUTO_INCREMENT NOT NULL, body LONGTEXT NOT NULL, headers LONGTEXT NOT NULL, queue_name VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL, available_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL, INDEX IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750 (queue_name, available_at, delivered_at, id), PRIMARY KEY (id))');
        $this->addSql('ALTER TABLE event ADD CONSTRAINT FK_3BAE0AA79B6B5FBA FOREIGN KEY (account_id) REFERENCES account (id)');
        $this->addSql('ALTER TABLE event ADD CONSTRAINT FK_3BAE0AA7DD03F01 FOREIGN KEY (connection_id) REFERENCES eventbrite_connection (id)');
        $this->addSql('ALTER TABLE eventbrite_connection ADD CONSTRAINT FK_818444C19B6B5FBA FOREIGN KEY (account_id) REFERENCES account (id)');
        $this->addSql('ALTER TABLE registration ADD CONSTRAINT FK_62A8A7A79B6B5FBA FOREIGN KEY (account_id) REFERENCES account (id)');
        $this->addSql('ALTER TABLE registration ADD CONSTRAINT FK_62A8A7A771F7E88B FOREIGN KEY (event_id) REFERENCES event (id)');
        $this->addSql('ALTER TABLE webhook_receipt ADD CONSTRAINT FK_7D04E8DDDD03F01 FOREIGN KEY (connection_id) REFERENCES eventbrite_connection (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event DROP FOREIGN KEY FK_3BAE0AA79B6B5FBA');
        $this->addSql('ALTER TABLE event DROP FOREIGN KEY FK_3BAE0AA7DD03F01');
        $this->addSql('ALTER TABLE eventbrite_connection DROP FOREIGN KEY FK_818444C19B6B5FBA');
        $this->addSql('ALTER TABLE registration DROP FOREIGN KEY FK_62A8A7A79B6B5FBA');
        $this->addSql('ALTER TABLE registration DROP FOREIGN KEY FK_62A8A7A771F7E88B');
        $this->addSql('ALTER TABLE webhook_receipt DROP FOREIGN KEY FK_7D04E8DDDD03F01');
        $this->addSql('DROP TABLE account');
        $this->addSql('DROP TABLE event');
        $this->addSql('DROP TABLE eventbrite_connection');
        $this->addSql('DROP TABLE registration');
        $this->addSql('DROP TABLE webhook_receipt');
        $this->addSql('DROP TABLE messenger_messages');
    }
}
