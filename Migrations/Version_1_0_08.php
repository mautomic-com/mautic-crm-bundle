<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use MauticPlugin\MautomicCrmBundle\Database\AbstractCrmMigration;

/**
 * Adds the history of stage changes, and who completed a task and when.
 *
 * Tasks that are already completed get the date and the author of their last change. Earlier stage changes are not
 * restored. MySQL can't roll back a CREATE or ALTER TABLE, so every step is safe to run again after a failure in between.
 */
class Version_1_0_08 extends AbstractCrmMigration
{
    private bool $hasColumns = false;

    protected function isApplicable(Schema $schema): bool
    {
        $tasks = $this->concatPrefix('mautomic_tasks');
        if (!$schema->hasTable($tasks)) {
            return false;
        }

        $this->hasColumns = $schema->getTable($tasks)->hasColumn('completed_at');

        return true;
    }

    protected function up(): void
    {
        $changes = $this->concatPrefix('mautomic_deal_stage_changes');
        $deals   = $this->concatPrefix('mautomic_deals');
        $stages  = $this->concatPrefix('mautomic_stages');
        $tasks   = $this->concatPrefix('mautomic_tasks');
        $keys    = '';
        foreach (['deal_id' => [$deals, 'CASCADE'], 'from_stage_id' => [$stages, 'SET NULL'], 'to_stage_id' => [$stages, 'SET NULL']] as $column => [$table, $onDelete]) {
            $index  = $this->generatePropertyName('mautomic_deal_stage_changes', 'idx', [$column]);
            $key    = $this->generatePropertyName('mautomic_deal_stage_changes', 'fk', [$column]);
            $keys .= ", INDEX {$index} ({$column}), CONSTRAINT {$key} FOREIGN KEY ({$column}) REFERENCES {$table} (id) ON DELETE {$onDelete}";
        }

        $this->addSql(<<<SQL
            CREATE TABLE IF NOT EXISTS {$changes} (
                id INT UNSIGNED AUTO_INCREMENT NOT NULL,
                deal_id INT UNSIGNED NOT NULL,
                from_stage_id INT UNSIGNED DEFAULT NULL,
                to_stage_id INT UNSIGNED DEFAULT NULL,
                from_name VARCHAR(191) NOT NULL,
                to_name VARCHAR(191) NOT NULL,
                changed_at DATETIME NOT NULL,
                changed_by INT DEFAULT NULL,
                changed_by_user VARCHAR(191) DEFAULT NULL,
                PRIMARY KEY (id)
                {$keys}
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC
            SQL);

        if (!$this->hasColumns) {
            $this->addSql(<<<SQL
                ALTER TABLE {$tasks}
                    ADD completed_at DATETIME DEFAULT NULL,
                    ADD completed_by INT DEFAULT NULL,
                    ADD completed_by_user VARCHAR(191) DEFAULT NULL
                SQL);
        }

        $this->addSql(<<<SQL
            UPDATE {$tasks}
            SET completed_at = COALESCE(date_modified, date_added),
                completed_by = IF(date_modified IS NULL, created_by, modified_by),
                completed_by_user = IF(date_modified IS NULL, created_by_user, modified_by_user)
            WHERE status = 'completed' AND completed_at IS NULL
            SQL);
    }
}
