<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use MauticPlugin\MautomicCrmBundle\Database\AbstractCrmMigration;

/**
 * Lets mailboxes sign in with Google or Microsoft instead of a password. Those that are here keep their password.
 *
 * MySQL can't roll back an ALTER TABLE, so every step is safe to run again after a failure in between.
 */
class Version_1_0_13 extends AbstractCrmMigration
{
    private const NEW_COLUMNS = [
        'auth'  => "VARCHAR(191) DEFAULT 'password' NOT NULL",
        'token' => 'LONGTEXT DEFAULT NULL',
    ];

    /** @var string[] */
    private array $missing = [];

    protected function isApplicable(Schema $schema): bool
    {
        $table = $this->concatPrefix('mautomic_mailboxes');
        if (!$schema->hasTable($table)) {
            return false;
        }
        $this->missing = array_values(array_filter(
            array_keys(self::NEW_COLUMNS),
            static fn (string $column): bool => !$schema->getTable($table)->hasColumn($column)
        ));

        return [] !== $this->missing;
    }

    protected function up(): void
    {
        foreach ($this->missing as $column) {
            $this->addSql("ALTER TABLE {$this->concatPrefix('mautomic_mailboxes')} ADD {$column} ".self::NEW_COLUMNS[$column]);
        }
    }
}
