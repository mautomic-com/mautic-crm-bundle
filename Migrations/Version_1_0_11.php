<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use MauticPlugin\MautomicCrmBundle\Database\AbstractCrmMigration;

/**
 * Adds CRM settings, files of deals, the source of a deal, imports and goals.
 *
 * MySQL can't roll back an ALTER TABLE, so every step is safe to run again after a failure in between.
 */
class Version_1_0_11 extends AbstractCrmMigration
{
    /** @var string[] columns that are already there, as table.column */
    private array $columns = [];

    private const NEW_COLUMNS = [
        'mautomic_deals' => [
            'source'      => 'VARCHAR(191) DEFAULT NULL',
            'external_id' => 'VARCHAR(191) DEFAULT NULL, ADD INDEX %prefix%mautomic_deal_external (external_id)',
            'stage_since' => 'DATETIME DEFAULT NULL',
        ],
        'mautomic_stages'             => ['day_limit' => 'INT DEFAULT NULL'],
        'mautomic_deal_stage_changes' => ['from_since' => 'DATETIME DEFAULT NULL'],
        'mautomic_tasks' => ['external_id' => 'VARCHAR(191) DEFAULT NULL, ADD INDEX %prefix%mautomic_task_external (external_id)'],
        'mautomic_notes' => ['external_id' => 'VARCHAR(191) DEFAULT NULL, ADD INDEX %prefix%mautomic_note_external (external_id)'],
    ];

    private const TABLE_OPTIONS = 'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC';

    protected function isApplicable(Schema $schema): bool
    {
        $deals = $this->concatPrefix('mautomic_deals');
        if (!$schema->hasTable($deals)) {
            return false;
        }

        foreach (self::NEW_COLUMNS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                if ($schema->getTable($this->concatPrefix($table))->hasColumn($column)) {
                    $this->columns[] = "{$table}.{$column}";
                }
            }
        }

        return true;
    }

    protected function up(): void
    {
        $this->addSql("CREATE TABLE IF NOT EXISTS {$this->concatPrefix('mautomic_settings')} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            name VARCHAR(191) NOT NULL,
            value LONGTEXT NOT NULL,
            UNIQUE INDEX {$this->concatPrefix('mautomic_setting_name_uniq')} (name),
            PRIMARY KEY (id)
        ) ".self::TABLE_OPTIONS);

        $this->addSql("CREATE TABLE IF NOT EXISTS {$this->concatPrefix('mautomic_deal_files')} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            deal_id INT UNSIGNED NOT NULL,
            name VARCHAR(191) NOT NULL,
            stored_name VARCHAR(191) NOT NULL,
            size INT NOT NULL,
            added_at DATETIME NOT NULL,
            added_by INT DEFAULT NULL,
            added_by_user VARCHAR(191) DEFAULT NULL,
            PRIMARY KEY (id)
            {$this->foreignKey('mautomic_deal_files', 'deal_id', 'mautomic_deals', 'CASCADE')}
        ) ".self::TABLE_OPTIONS);

        $this->addSql("CREATE TABLE IF NOT EXISTS {$this->concatPrefix('mautomic_imports')} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            type VARCHAR(191) NOT NULL,
            name VARCHAR(191) NOT NULL,
            stored_name VARCHAR(191) NOT NULL,
            status VARCHAR(191) NOT NULL,
            options JSON NOT NULL,
            total_rows INT NOT NULL,
            last_row INT NOT NULL,
            file_offset INT NOT NULL,
            created_records INT NOT NULL,
            updated_records INT NOT NULL,
            skipped_rows INT NOT NULL,
            locked_until DATETIME DEFAULT NULL,
            finished_at DATETIME DEFAULT NULL,
            added_at DATETIME NOT NULL,
            added_by INT NOT NULL,
            added_by_user VARCHAR(191) DEFAULT NULL,
            INDEX {$this->concatPrefix('mautomic_import_status')} (status),
            PRIMARY KEY (id)
        ) ".self::TABLE_OPTIONS);

        $this->addSql("CREATE TABLE IF NOT EXISTS {$this->concatPrefix('mautomic_goals')} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            since DATE NOT NULL,
            amount NUMERIC(15, 2) NOT NULL,
            currency VARCHAR(191) NOT NULL,
            period VARCHAR(191) NOT NULL,
            UNIQUE INDEX {$this->concatPrefix('mautomic_goal_uniq')} (user_id, since),
            PRIMARY KEY (id)
            {$this->foreignKey('mautomic_goals', 'user_id', 'users', 'CASCADE')}
        ) ".self::TABLE_OPTIONS);

        $this->addSql("CREATE TABLE IF NOT EXISTS {$this->concatPrefix('mautomic_access_keys')} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            name VARCHAR(191) NOT NULL,
            hash VARCHAR(191) NOT NULL,
            added_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            last_used_at DATETIME DEFAULT NULL,
            UNIQUE INDEX {$this->concatPrefix('mautomic_access_key_uniq')} (hash),
            PRIMARY KEY (id)
            {$this->foreignKey('mautomic_access_keys', 'user_id', 'users', 'CASCADE')}
        ) ".self::TABLE_OPTIONS);

        foreach (self::NEW_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                if (!in_array("{$table}.{$column}", $this->columns, true)) {
                    $this->addSql("ALTER TABLE {$this->concatPrefix($table)} ADD {$column} ".str_replace('%prefix%', $this->concatPrefix(''), $definition));
                }
            }
        }

        // Since when deals are in their stage, from the changes recorded so far. A deal without any is there since it was added.
        $deals   = $this->concatPrefix('mautomic_deals');
        $changes = $this->concatPrefix('mautomic_deal_stage_changes');
        $this->addSql("UPDATE {$deals} d
            LEFT JOIN (SELECT deal_id, MAX(changed_at) AS since FROM {$changes} GROUP BY deal_id) c ON c.deal_id = d.id
            SET d.stage_since = COALESCE(c.since, d.date_added)
            WHERE d.stage_since IS NULL");
        $this->addSql("UPDATE {$changes} c
            INNER JOIN {$deals} d ON d.id = c.deal_id
            LEFT JOIN (
                SELECT later.id, MAX(earlier.changed_at) AS since
                FROM {$changes} later
                INNER JOIN {$changes} earlier ON earlier.deal_id = later.deal_id AND earlier.id < later.id
                GROUP BY later.id
            ) p ON p.id = c.id
            SET c.from_since = COALESCE(p.since, d.date_added)
            WHERE c.from_since IS NULL");
    }

    private function foreignKey(string $table, string $column, string $references, string $onDelete): string
    {
        $index = $this->generatePropertyName($table, 'idx', [$column]);
        $key   = $this->generatePropertyName($table, 'fk', [$column]);

        return ", INDEX {$index} ({$column}), CONSTRAINT {$key} FOREIGN KEY ({$column}) REFERENCES {$this->concatPrefix($references)} (id) ON DELETE {$onDelete}";
    }
}
