<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use MauticPlugin\MautomicCrmBundle\Database\AbstractCrmMigration;

/**
 * Adds the type of a task's reminder and the time until which the task is snoozed.
 *
 * MySQL can't roll back an ALTER TABLE, so every step is safe to run again after a failure in between.
 */
class Version_1_0_10 extends AbstractCrmMigration
{
    private bool $hasColumns = false;

    protected function isApplicable(Schema $schema): bool
    {
        $tasks = $this->concatPrefix('mautomic_tasks');
        if (!$schema->hasTable($tasks)) {
            return false;
        }

        $this->hasColumns = $schema->getTable($tasks)->hasColumn('reminder_type');

        return true;
    }

    protected function up(): void
    {
        $tasks = $this->concatPrefix('mautomic_tasks');

        if (!$this->hasColumns) {
            $this->addSql("ALTER TABLE {$tasks} ADD reminder_type VARCHAR(20) DEFAULT NULL, ADD snoozed_until DATETIME DEFAULT NULL");
        }

        $this->addSql("UPDATE {$tasks} SET reminder_type = 'custom' WHERE reminder_date IS NOT NULL AND reminder_type IS NULL");
    }
}
