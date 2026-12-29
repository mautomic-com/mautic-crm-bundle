<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use MauticPlugin\MautomicCrmBundle\Database\AbstractCrmMigration;

/**
 * Adds the saved views of the deal list.
 */
class Version_1_0_07 extends AbstractCrmMigration
{
    protected function isApplicable(Schema $schema): bool
    {
        return $schema->hasTable($this->concatPrefix('mautomic_deals'))
            && !$schema->hasTable($this->concatPrefix('mautomic_deal_views'));
    }

    protected function up(): void
    {
        $views = $this->concatPrefix('mautomic_deal_views');

        $this->addSql(<<<SQL
            CREATE TABLE IF NOT EXISTS {$views} (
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
                filters JSON NOT NULL COMMENT '(DC2Type:json)',
                is_shared TINYINT(1) NOT NULL,
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC
            SQL);
    }
}
