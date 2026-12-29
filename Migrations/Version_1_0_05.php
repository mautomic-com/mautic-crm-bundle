<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use MauticPlugin\MautomicCrmBundle\Database\AbstractCrmMigration;

/**
 * Adds the people on a deal and moves the contact of every existing deal there.
 *
 * MySQL can't roll back a CREATE TABLE, so both steps are safe to run again after a failure in between.
 */
class Version_1_0_05 extends AbstractCrmMigration
{
    private const TABLE = 'mautomic_deal_contacts';

    protected function isApplicable(Schema $schema): bool
    {
        return $schema->hasTable($this->concatPrefix('mautomic_deals'));
    }

    protected function up(): void
    {
        $people   = $this->concatPrefix(self::TABLE);
        $deals    = $this->concatPrefix('mautomic_deals');
        $contacts = $this->concatPrefix('leads');
        $dealFk   = $this->generatePropertyName(self::TABLE, 'fk', ['deal_id']);
        $personFk = $this->generatePropertyName(self::TABLE, 'fk', ['contact_id']);
        $dealIdx  = $this->generatePropertyName(self::TABLE, 'idx', ['deal_id']);
        $personIx = $this->generatePropertyName(self::TABLE, 'idx', ['contact_id']);

        $this->addSql(<<<SQL
            CREATE TABLE IF NOT EXISTS {$people} (
                id INT UNSIGNED AUTO_INCREMENT NOT NULL,
                deal_id INT UNSIGNED NOT NULL,
                contact_id BIGINT UNSIGNED NOT NULL,
                role VARCHAR(32) DEFAULT NULL,
                INDEX {$dealIdx} (deal_id),
                INDEX {$personIx} (contact_id),
                UNIQUE INDEX {$this->concatPrefix('mautomic_deal_contact_uniq')} (deal_id, contact_id),
                PRIMARY KEY (id),
                CONSTRAINT {$dealFk} FOREIGN KEY (deal_id) REFERENCES {$deals} (id) ON DELETE CASCADE,
                CONSTRAINT {$personFk} FOREIGN KEY (contact_id) REFERENCES {$contacts} (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC
            SQL);

        $this->addSql(<<<SQL
            INSERT INTO {$people} (deal_id, contact_id)
            SELECT d.id, d.contact_id
            FROM {$deals} d
            LEFT JOIN {$people} p ON p.deal_id = d.id AND p.contact_id = d.contact_id
            WHERE d.contact_id IS NOT NULL AND p.id IS NULL
            SQL);
    }
}
