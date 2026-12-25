<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Helper;

use MauticPlugin\MautomicCrmBundle\Helper\SalesGoals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SalesGoalsTest extends TestCase
{
    #[DataProvider('ranges')]
    public function testRange(string $view, string $now, string $from, string $until): void
    {
        [$start, $end] = SalesGoals::getRange($view, new \DateTimeImmutable($now));

        $this->assertSame([$from.' 00:00', $until.' 00:00'], [$start->format('Y-m-d H:i'), $end->format('Y-m-d H:i')]);
    }

    /**
     * @return iterable<array{string, string, string, string}>
     */
    public static function ranges(): iterable
    {
        yield ['month', '2027-01-31 23:59', '2027-01-01', '2027-02-01'];
        yield ['quarter', '2027-05-31 10:00', '2027-04-01', '2027-07-01'];
        yield ['quarter', '2027-12-01 00:00', '2027-10-01', '2028-01-01'];
        yield ['year', '2028-02-29 10:00', '2028-01-01', '2029-01-01'];
        yield ['last_month', '2027-03-31 10:00', '2027-02-01', '2027-03-01'];
        yield ['last_month', '2027-01-15 10:00', '2026-12-01', '2027-01-01'];
        yield ['last_quarter', '2027-02-28 10:00', '2026-10-01', '2027-01-01'];
        yield ['last_year', '2027-02-28 10:00', '2026-01-01', '2027-01-01'];
        yield ['unknown', '2027-02-28 10:00', '2027-02-01', '2027-03-01'];
    }
}
