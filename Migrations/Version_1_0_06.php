<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use MauticPlugin\MautomicCrmBundle\Database\AbstractCrmMigration;

/**
 * Adds the reasons why deals were lost, and the date when a deal was won or lost.
 *
 * Deals that are already closed get the date of their last stage change from the audit log, or of their last change.
 * MySQL can't roll back a CREATE or ALTER TABLE, so every step is safe to run again after a failure in between.
 */
class Version_1_0_06 extends AbstractCrmMigration
{
    private bool $hasColumns = false;

    protected function isApplicable(Schema $schema): bool
    {
        $deals = $this->concatPrefix('mautomic_deals');
        if (!$schema->hasTable($deals)) {
            return false;
        }

        $this->hasColumns = $schema->getTable($deals)->hasColumn('closed_at');

        return true;
    }

    protected function up(): void
    {
        $reasons  = $this->concatPrefix('mautomic_lost_reasons');
        $deals    = $this->concatPrefix('mautomic_deals');
        $stages   = $this->concatPrefix('mautomic_stages');
        $auditLog = $this->concatPrefix('audit_log');
        $reasonFk = $this->generatePropertyName('mautomic_deals', 'fk', ['lost_reason_id']);
        $reasonIx = $this->generatePropertyName('mautomic_deals', 'idx', ['lost_reason_id']);

        $this->addSql(<<<SQL
            CREATE TABLE IF NOT EXISTS {$reasons} (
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
                reason_order INT NOT NULL,
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC
            SQL);

        if (!$this->hasColumns) {
            $this->addSql(<<<SQL
                ALTER TABLE {$deals}
                    ADD lost_reason_id INT UNSIGNED DEFAULT NULL,
                    ADD closed_at DATETIME DEFAULT NULL,
                    ADD lost_comment LONGTEXT DEFAULT NULL,
                    ADD INDEX {$reasonIx} (lost_reason_id),
                    ADD CONSTRAINT {$reasonFk} FOREIGN KEY (lost_reason_id) REFERENCES {$reasons} (id) ON DELETE SET NULL
                SQL);
        }

        $this->addSql(<<<SQL
            UPDATE {$deals} d
            INNER JOIN {$stages} s ON s.id = d.stage_id
            SET d.closed_at = COALESCE(
                (
                    SELECT MAX(a.date_added)
                    FROM {$auditLog} a
                    WHERE a.bundle = 'mautomic_crm' AND a.object = 'mautomic_crm.deal' AND a.object_id = d.id
                        AND a.details LIKE '%s:5:"stage";%'
                ),
                d.date_modified,
                d.date_added
            )
            WHERE s.stage_type IN ('won', 'lost') AND d.closed_at IS NULL
            SQL);
    }
}
