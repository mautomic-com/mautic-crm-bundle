<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Adds CRM settings, files of deals and the source of a deal.
 *
 * MySQL can't roll back an ALTER TABLE, so every step is safe to run again after a failure in between.
 */
class Version_1_0_11 extends AbstractMigration
{
    private bool $hasSource = false;

    private const TABLE_OPTIONS = 'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC';

    protected function isApplicable(Schema $schema): bool
    {
        $deals = $this->concatPrefix('mautomic_deals');
        if (!$schema->hasTable($deals)) {
            return false;
        }

        $this->hasSource = $schema->getTable($deals)->hasColumn('source');

        return true;
    }

    protected function up(): void
    {
        $this->addSql("CREATE TABLE IF NOT EXISTS {$this->concatPrefix('mautomic_settings')} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            name VARCHAR(191) NOT NULL,
            value LONGTEXT NOT NULL,
            UNIQUE INDEX mautomic_setting_name_uniq (name),
            PRIMARY KEY (id)
        ) ".self::TABLE_OPTIONS);

        $this->addSql("CREATE TABLE IF NOT EXISTS {$this->concatPrefix('mautomic_deal_files')} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            deal_id INT UNSIGNED NOT NULL,
            name VARCHAR(191) NOT NULL,
            stored VARCHAR(191) NOT NULL,
            size INT NOT NULL,
            added_at DATETIME NOT NULL,
            added_by INT DEFAULT NULL,
            added_by_user VARCHAR(191) DEFAULT NULL,
            PRIMARY KEY (id)
            {$this->foreignKey('mautomic_deal_files', 'deal_id', 'mautomic_deals', 'CASCADE')}
        ) ".self::TABLE_OPTIONS);

        if (!$this->hasSource) {
            $this->addSql("ALTER TABLE {$this->concatPrefix('mautomic_deals')} ADD source VARCHAR(191) DEFAULT NULL");
        }
    }

    private function foreignKey(string $table, string $column, string $references, string $onDelete): string
    {
        $index = $this->generatePropertyName($table, 'idx', [$column]);
        $key   = $this->generatePropertyName($table, 'fk', [$column]);

        return ", INDEX {$index} ({$column}), CONSTRAINT {$key} FOREIGN KEY ({$column}) REFERENCES {$this->concatPrefix($references)} (id) ON DELETE {$onDelete}";
    }
}
