<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Migrations;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MautomicCrmBundle\Database\AbstractCrmMigration;
use PHPUnit\Framework\TestCase;

final class MigrationOrderTest extends TestCase
{
    public function testMigrationsRunFromTheOldestVersionToTheNewest(): void
    {
        // The order in which Mautic runs them: by name, so 1_0_10 would come before 1_0_5
        $files = array_values(array_diff((array) scandir(__DIR__.'/../../../Migrations'), ['.', '..']));
        $this->assertNotEmpty($files);

        $versions = array_map(static function (string $file): string {
            self::assertMatchesRegularExpression('/^Version_\d+_\d+_\d{2}\.php$/', $file);

            return implode('.', array_map(intval(...), explode('_', substr($file, 8, -4))));
        }, $files);

        $sorted = $versions;
        usort($sorted, version_compare(...));
        $this->assertSame($sorted, $versions);
    }

    public function testMigrationsKnowThePrefixOfTheTablesAlsoWhenMauticDoesNotPassIt(): void
    {
        foreach ((array) glob(__DIR__.'/../../../Migrations/Version_*.php') as $file) {
            require_once (string) $file;
            $class = 'MauticPlugin\\MautomicCrmBundle\\Migrations\\'.basename((string) $file, '.php');
            $this->assertTrue(is_subclass_of($class, AbstractCrmMigration::class), $class);

            $prefix = new \ReflectionProperty($class, 'tablePrefix');
            $this->assertSame('mt_', $prefix->getValue(new $class($this->createMock(EntityManagerInterface::class), 'mt_')));
            $this->assertSame(defined('MAUTIC_TABLE_PREFIX') ? MAUTIC_TABLE_PREFIX : '', $prefix->getValue(new $class($this->createMock(EntityManagerInterface::class), '')));
        }
    }
}
