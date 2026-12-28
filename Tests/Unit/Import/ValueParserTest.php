<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Import;

use MauticPlugin\MautomicCrmBundle\Import\ImportException;
use MauticPlugin\MautomicCrmBundle\Import\ValueParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ValueParserTest extends TestCase
{
    #[DataProvider('amountProvider')]
    public function testAmount(string $text, ?string $expected): void
    {
        $this->assertSame($expected, ValueParser::amount($text));
    }

    /**
     * @return iterable<array{string, ?string}>
     */
    public static function amountProvider(): iterable
    {
        yield ['', null];
        yield ['0', '0.00'];
        yield ['1200', '1200.00'];
        yield ['1200.5', '1200.50'];
        yield ['1200,50', '1200.50'];
        yield ['1,200.50', '1200.50'];
        yield ['1.200,50', '1200.50'];
        yield ['1,200', '1200.00'];
        yield ['1.234.567', '1234567.00'];
        yield ['1,234,567.89', '1234567.89'];
        yield ["1\u{a0}200,50 zł", '1200.50'];
        yield ['$12,000', '12000.00'];
        yield ['0.125', '0.13'];
        yield ['-50', '-50.00'];
        yield ['1.0E7', '10000000.00'];
        yield ['1,25E+06', '1250000.00'];
    }

    #[DataProvider('numberProvider')]
    public function testNumber(string $text, string $expected): void
    {
        $this->assertSame($expected, ValueParser::number($text, true));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function numberProvider(): iterable
    {
        yield ['1.200,50', '1200.50'];
        yield ['1,200', '1200'];
        yield ['1.125', '1.125'];
        yield ['12,5', '12.5'];
        yield ['3', '3'];
    }

    #[DataProvider('dateProvider')]
    public function testDate(string $text, bool $isDayFirst, ?string $expected): void
    {
        $this->assertSame($expected, ValueParser::date($text, $isDayFirst)?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'));
    }

    /**
     * @return iterable<array{string, bool, ?string}>
     */
    public static function dateProvider(): iterable
    {
        yield ['', true, null];
        yield ['2027-01-31', true, '2027-01-31 00:00'];
        yield ['2027-01-31 14:05', true, '2027-01-31 14:05'];
        yield ['2027-01-31T14:05:10.123Z', true, '2027-01-31 14:05'];
        yield ['2027-01-31T14:05:10+02:00', true, '2027-01-31 12:05'];
        yield ['03/04/2027', true, '2027-04-03 00:00'];
        yield ['03/04/2027', false, '2027-03-04 00:00'];
        yield ['3.4.2027', false, '2027-04-03 00:00'];
        yield ['1/31/2027 2:05 PM', false, '2027-01-31 14:05'];
        yield ['1/31/2027 12:05 am', false, '2027-01-31 00:05'];
        yield ['1801404300000', true, '2027-01-31 14:05'];
    }

    #[DataProvider('wrongProvider')]
    public function testWrongValues(string $type, string $text): void
    {
        $this->expectException(ImportException::class);

        'amount' === $type ? ValueParser::amount($text) : ValueParser::date($text, true);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function wrongProvider(): iterable
    {
        yield ['amount', 'a lot'];
        yield ['amount', '12-13'];
        yield ['amount', '99999999999999999'];
        yield ['date', 'soon'];
        yield ['date', '2027-02-30'];
        yield ['date', '13/13/2027'];
        yield ['date', '31/01/27'];
    }

    public function testPeople(): void
    {
        $this->assertSame(
            ['people' => ['jane@example.com' => 'Jane Doe', 'tom@example.com' => 'Tom', 'ann@example.com' => ''], 'unknown' => ['Bob Smith']],
            ValueParser::people('Jane Doe (Jane@example.com); Tom <tom@example.com>, ann@example.com;Bob Smith')
        );
        $this->assertSame(['people' => [], 'unknown' => []], ValueParser::people(''));
    }

    public function testText(): void
    {
        $this->assertSame('a < b & c', ValueParser::text('a < b & c'));
        $this->assertSame("First & last\nSecond\nThird", ValueParser::text('<div><p>First&nbsp;&amp; last</p><p>Second<br/>Third</p></div>'));
    }
}
