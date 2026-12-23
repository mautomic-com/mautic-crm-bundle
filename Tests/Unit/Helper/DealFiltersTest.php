<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Helper;

use MauticPlugin\MautomicCrmBundle\Helper\DealFilters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DealFiltersTest extends TestCase
{
    /**
     * @param array<mixed>         $query
     * @param array<string, mixed> $expected
     */
    #[DataProvider('queries')]
    public function testOnlyValidFiltersAreUsed(array $query, array $expected): void
    {
        $types = ['number' => 'number', 'day' => 'date', 'vip' => 'boolean', 'source' => 'select', '2026' => 'text'];

        $this->assertSame($expected, DealFilters::fromQuery($query, $types)->toQuery());
    }

    /**
     * @return iterable<string, array{array<mixed>, array<string, mixed>}>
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
            ['owner' => 'you', 'company' => '-1', 'close' => 'custom', 'from' => '2026-02-31', 'to' => 'today', 'min' => '-5', 'max' => '1e9'],
            [],
        ];
        yield 'list only' => [
            ['pipeline' => '1', 'stage' => '2', 'status' => 'open', 'owner' => 'me'],
            ['pipeline' => 1, 'stage' => 2, 'status' => 'open', 'owner' => 'me'],
        ];
        yield 'unknown status' => [['status' => 'closed', 'pipeline' => '0', 'stage' => 'x'], []];
        yield 'custom fields' => [
            ['cf' => [
                'number' => ['from' => '-5', 'to' => '10.5'],
                'day'    => ['from' => '2026-02-01', 'to' => ''],
                'vip'    => '0',
                'source' => ' Trade fair ',
                '2026'   => 'x',
            ]],
            ['cf' => [
                'number' => ['from' => '-5', 'to' => '10.5'],
                'day'    => ['from' => '2026-02-01'],
                'vip'    => '0',
                'source' => 'Trade fair',
                '2026'   => 'x',
            ]],
        ];
        yield 'custom fields that make no sense' => [
            ['cf' => ['number' => '5', 'day' => ['from' => 'x'], 'vip' => 'yes', 'source' => ['a'], 'deleted' => 'x', '2026' => ' ']],
            [],
        ];
        yield 'custom fields are not a list' => [['cf' => 'x'], []];
        yield 'arrays' => [['owner' => ['1'], 'close' => ['this_month'], 'from' => ['x'], 'min' => ['1']], []];
    }

    public function testTheBoardHasFewerFilters(): void
    {
        $query = ['pipeline' => '1', 'stage' => '2', 'status' => 'won', 'cf' => ['source' => 'Fair'], 'min' => '5'];

        $this->assertSame(['min' => '5'], DealFilters::forBoard(['owner' => 'me'] + $query)->toQuery());
        $this->assertSame(['owner' => 3, 'min' => '5'], DealFilters::forBoard(['owner' => '3'] + $query)->toQuery());
    }

    public function testMeIsTheUserWhoLooks(): void
    {
        $filters = DealFilters::fromQuery(['owner' => 'me', 'status' => 'open']);

        $this->assertSame(['status' => 'open', 'owner' => 7], $filters->forUser(7)->toQuery());
        $this->assertSame(['status' => 'open', 'owner' => 'me'], $filters->toQuery());
        $this->assertSame(['owner' => 3], DealFilters::fromQuery(['owner' => '3'])->forUser(7)->toQuery());
    }

    #[DataProvider('periods')]
    public function testPeriods(string $period, string $today, ?string $from, string $to): void
    {
        $filters = DealFilters::fromQuery(['close' => $period]);

        $this->assertSame([$from, $to], $filters->getCloseRange(new \DateTimeImmutable($today)));
    }

    /**
     * @return iterable<string, array{string, string, ?string, string}>
     */
    public static function periods(): iterable
    {
        yield 'this month' => ['this_month', '2028-02-29', '2028-02-01', '2028-02-29'];
        yield 'next month from a longer month' => ['next_month', '2026-01-31', '2026-02-01', '2026-02-28'];
        yield 'next month in December' => ['next_month', '2026-12-23', '2027-01-01', '2027-01-31'];
        yield 'past' => ['past', '2026-03-01', null, '2026-02-28'];
        yield 'first month of a quarter' => ['this_quarter', '2026-04-30', '2026-04-01', '2026-06-30'];
        yield 'last month of a quarter' => ['this_quarter', '2026-12-31', '2026-10-01', '2026-12-31'];
    }
}
