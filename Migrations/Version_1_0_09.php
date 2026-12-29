<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use MauticPlugin\MautomicCrmBundle\Database\AbstractCrmMigration;

/**
 * Adds the campaign that a stage starts, and the deal that brought a contact into a campaign.
 *
 * MySQL can't roll back a CREATE or ALTER TABLE, so every step is safe to run again after a failure in between.
 */
class Version_1_0_09 extends AbstractCrmMigration
{
    private bool $hasColumns = false;

    protected function isApplicable(Schema $schema): bool
    {
        $stages = $this->concatPrefix('mautomic_stages');
        if (!$schema->hasTable($stages)) {
            return false;
        }

        $this->hasColumns = $schema->getTable($stages)->hasColumn('campaign_id');

        return true;
    }

    protected function up(): void
    {
        $table     = $this->concatPrefix('mautomic_campaign_deals');
        $campaigns = $this->concatPrefix('campaigns');
        $keys      = '';
        foreach (['campaign_id' => [$campaigns, 'CASCADE'], 'contact_id' => [$this->concatPrefix('leads'), 'CASCADE'], 'deal_id' => [$this->concatPrefix('mautomic_deals'), 'SET NULL']] as $column => [$target, $onDelete]) {
            $index  = $this->generatePropertyName('mautomic_campaign_deals', 'idx', [$column]);
            $key    = $this->generatePropertyName('mautomic_campaign_deals', 'fk', [$column]);
            $keys .= ", INDEX {$index} ({$column}), CONSTRAINT {$key} FOREIGN KEY ({$column}) REFERENCES {$target} (id) ON DELETE {$onDelete}";
        }

        $this->addSql(<<<SQL
            CREATE TABLE IF NOT EXISTS {$table} (
                id INT UNSIGNED AUTO_INCREMENT NOT NULL,
                campaign_id INT UNSIGNED NOT NULL,
                contact_id BIGINT UNSIGNED NOT NULL,
                deal_id INT UNSIGNED DEFAULT NULL,
                rotation INT NOT NULL,
                UNIQUE INDEX {$this->concatPrefix('mautomic_campaign_deal_uniq')} (campaign_id, contact_id, rotation),
                PRIMARY KEY (id)
                {$keys}
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC
            SQL);

        if (!$this->hasColumns) {
            $stages = $this->concatPrefix('mautomic_stages');
            $index  = $this->generatePropertyName('mautomic_stages', 'idx', ['campaign_id']);
            $key    = $this->generatePropertyName('mautomic_stages', 'fk', ['campaign_id']);
            $this->addSql(<<<SQL
                ALTER TABLE {$stages}
                    ADD campaign_id INT UNSIGNED DEFAULT NULL,
                    ADD all_people TINYINT(1) DEFAULT 0 NOT NULL,
                    ADD INDEX {$index} (campaign_id),
                    ADD CONSTRAINT {$key} FOREIGN KEY (campaign_id) REFERENCES {$campaigns} (id) ON DELETE SET NULL
                SQL);
        }
    }
}
