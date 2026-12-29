<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Database;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Base of the plugin's migrations.
 *
 * Mautic runs all files in Migrations/ in the order of their names on every update, so the numbers in the names have
 * two digits (Version_1_0_05 comes before Version_1_0_10).
 */
abstract class AbstractCrmMigration extends AbstractMigration
{
    public function __construct(EntityManagerInterface $entityManager, string $tablePrefix)
    {
        // Mautic passes the prefix from the environment, which is empty when it is set in config/local.php only.
        parent::__construct($entityManager, '' === $tablePrefix && defined('MAUTIC_TABLE_PREFIX') ? (string) MAUTIC_TABLE_PREFIX : $tablePrefix);
    }
}
