<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use MauticPlugin\MautomicCrmBundle\Database\AbstractCrmMigration;

/**
 * Adds the CRM inbox: mailboxes, conversations and messages.
 *
 * MySQL can't roll back a CREATE TABLE, so every step is safe to run again after a failure in between.
 */
class Version_1_0_12 extends AbstractCrmMigration
{
    private const TABLE_OPTIONS = 'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC';

    protected function isApplicable(Schema $schema): bool
    {
        return $schema->hasTable($this->concatPrefix('mautomic_deals'))
            && !$schema->hasTable($this->concatPrefix('mautomic_mail_messages'));
    }

    protected function up(): void
    {
        $this->addSql("CREATE TABLE IF NOT EXISTS {$this->concatPrefix('mautomic_mailboxes')} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            is_published TINYINT(1) NOT NULL,
            date_added DATETIME DEFAULT NULL,
            created_by INT DEFAULT NULL,
            created_by_user VARCHAR(191) DEFAULT NULL,
            date_modified DATETIME DEFAULT NULL,
            modified_by INT DEFAULT NULL,
            modified_by_user VARCHAR(191) DEFAULT NULL,
            checked_out DATETIME DEFAULT NULL,
            checked_out_by INT DEFAULT NULL,
            checked_out_by_user VARCHAR(191) DEFAULT NULL,
            name VARCHAR(191) NOT NULL,
            email VARCHAR(191) NOT NULL,
            username VARCHAR(191) DEFAULT NULL,
            password LONGTEXT NOT NULL,
            imap_host VARCHAR(191) NOT NULL,
            imap_port INT NOT NULL,
            imap_security VARCHAR(191) NOT NULL,
            smtp_host VARCHAR(191) NOT NULL,
            smtp_port INT NOT NULL,
            smtp_security VARCHAR(191) NOT NULL,
            since DATE NOT NULL,
            folders JSON NOT NULL COMMENT '(DC2Type:json)',
            locked_until DATETIME DEFAULT NULL,
            checked_at DATETIME DEFAULT NULL,
            error VARCHAR(191) DEFAULT NULL,
            error_detail LONGTEXT DEFAULT NULL,
            PRIMARY KEY (id)
        ) ".self::TABLE_OPTIONS);

        $this->addSql("CREATE TABLE IF NOT EXISTS {$this->concatPrefix('mautomic_mail_threads')} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            mailbox_id INT UNSIGNED NOT NULL,
            owner_id INT UNSIGNED DEFAULT NULL,
            contact_id BIGINT UNSIGNED DEFAULT NULL,
            deal_id INT UNSIGNED DEFAULT NULL,
            subject LONGTEXT NOT NULL,
            person_name VARCHAR(191) NOT NULL,
            person_email VARCHAR(191) NOT NULL,
            snippet VARCHAR(191) NOT NULL,
            status VARCHAR(191) NOT NULL,
            is_read TINYINT(1) NOT NULL,
            is_answered TINYINT(1) NOT NULL,
            last_message_at DATETIME NOT NULL,
            INDEX {$this->concatPrefix('mautomic_mail_thread_status')} (status, last_message_at),
            INDEX {$this->concatPrefix('mautomic_mail_thread_person')} (person_email),
            PRIMARY KEY (id)
            {$this->foreignKey('mautomic_mail_threads', 'mailbox_id', 'mautomic_mailboxes', 'CASCADE')}
            {$this->foreignKey('mautomic_mail_threads', 'owner_id', 'users', 'SET NULL')}
            {$this->foreignKey('mautomic_mail_threads', 'contact_id', 'leads', 'SET NULL')}
            {$this->foreignKey('mautomic_mail_threads', 'deal_id', 'mautomic_deals', 'SET NULL')}
        ) ".self::TABLE_OPTIONS);

        $this->addSql("CREATE TABLE IF NOT EXISTS {$this->concatPrefix('mautomic_mail_messages')} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            thread_id INT UNSIGNED NOT NULL,
            mailbox_id INT UNSIGNED NOT NULL,
            message_id LONGTEXT NOT NULL,
            hash VARCHAR(191) NOT NULL,
            root_hash VARCHAR(191) NOT NULL,
            is_ours TINYINT(1) NOT NULL,
            sender JSON NOT NULL COMMENT '(DC2Type:json)',
            recipients JSON NOT NULL COMMENT '(DC2Type:json)',
            copies JSON NOT NULL COMMENT '(DC2Type:json)',
            person JSON NOT NULL COMMENT '(DC2Type:json)',
            subject LONGTEXT NOT NULL,
            message_text LONGTEXT NOT NULL,
            attachments JSON NOT NULL COMMENT '(DC2Type:json)',
            sent_at DATETIME NOT NULL,
            folder VARCHAR(191) DEFAULT NULL,
            uid BIGINT DEFAULT NULL,
            sent_by_user VARCHAR(191) DEFAULT NULL,
            UNIQUE INDEX {$this->concatPrefix('mautomic_mail_message_uniq')} (mailbox_id, hash),
            INDEX {$this->concatPrefix('mautomic_mail_message_root')} (root_hash),
            PRIMARY KEY (id)
            {$this->foreignKey('mautomic_mail_messages', 'thread_id', 'mautomic_mail_threads', 'CASCADE')}
            {$this->foreignKey('mautomic_mail_messages', 'mailbox_id', 'mautomic_mailboxes', 'CASCADE')}
        ) ".self::TABLE_OPTIONS);
    }

    private function foreignKey(string $table, string $column, string $references, string $onDelete): string
    {
        $index = $this->generatePropertyName($table, 'idx', [$column]);
        $key   = $this->generatePropertyName($table, 'fk', [$column]);

        return ", INDEX {$index} ({$column}), CONSTRAINT {$key} FOREIGN KEY ({$column}) REFERENCES {$this->concatPrefix($references)} (id) ON DELETE {$onDelete}";
    }
}
