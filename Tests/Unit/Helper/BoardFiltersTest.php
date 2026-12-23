<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Helper;

use MauticPlugin\MautomicCrmBundle\Helper\BoardFilters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BoardFiltersTest extends TestCase
{
    /**
     * @param array<mixed>              $query
     * @param array<string, int|string> $expected
     */
    #[DataProvider('queries')]
    public function testOnlyValidFiltersAreUsed(array $query, array $expected): void
    {
        $this->assertSame($expected, BoardFilters::fromQuery($query)->toQuery());
    }

    /**
     * @return iterable<string, array{array<mixed>, array<string, int|string>}>
     */
    public static function queries(): iterable
    {
        yield 'none' => [[], []];
        yield 'all' => [
            ['owner' => '2', 'company' => '7', 'close' => 'this_month', 'min' => '100', 'max' => '2500.50'],
            ['owner' => 2, 'company' => 7, 'close' => 'this_month', 'min' => '100', 'max' => '2500.50'],
        ];
        yield 'dates' => [['from' => '2026-02-01', 'to' => '2026-02-28'], ['from' => '2026-02-01', 'to' => '2026-02-28']];
        yield 'a period wins over dates' => [['close' => 'next_month', 'from' => '2026-02-01'], ['close' => 'next_month']];
        yield 'empty values' => [['owner' => '', 'company' => '', 'close' => '', 'from' => '', 'min' => ''], []];
        yield 'nonsense' => [
            ['owner' => 'me', 'company' => '-1', 'close' => 'custom', 'from' => '2026-02-31', 'to' => 'today', 'min' => '-5', 'max' => '1e9'],
            [],
        ];
        yield 'arrays' => [['owner' => ['1'], 'close' => ['this_month'], 'from' => ['x'], 'min' => ['1']], []];
    }

    #[DataProvider('periods')]
    public function testPeriods(string $period, string $today, string $from, string $to): void
    {
        $filters = BoardFilters::fromQuery(['close' => $period]);

        $this->assertSame([$from, $to], $filters->getCloseRange(new \DateTimeImmutable($today)));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function periods(): iterable
    {
        yield 'this month' => ['this_month', '2028-02-29', '2028-02-01', '2028-02-29'];
        yield 'next month from a longer month' => ['next_month', '2026-01-31', '2026-02-01', '2026-02-28'];
        yield 'next month in December' => ['next_month', '2026-12-23', '2027-01-01', '2027-01-31'];
        yield 'first month of a quarter' => ['this_quarter', '2026-04-30', '2026-04-01', '2026-06-30'];
        yield 'last month of a quarter' => ['this_quarter', '2026-12-31', '2026-10-01', '2026-12-31'];
    }
}
