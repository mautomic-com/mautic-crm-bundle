<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Import;

use MauticPlugin\MautomicCrmBundle\Import\CsvFile;
use MauticPlugin\MautomicCrmBundle\Import\ImportException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CsvFileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'crm');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    #[DataProvider('fileProvider')]
    public function testFormats(string $content): void
    {
        file_put_contents($this->path, $content);
        $file = new CsvFile($this->path);
        $rows = iterator_to_array($file->read());

        $this->assertSame(['Name', 'Note'], $file->getHeaders());
        $this->assertSame([2, 4], array_keys($rows), 'The empty row counts, as in a spreadsheet.');
        $this->assertSame(['Żółw', "two\nlines, one"], $rows[2]['values']);
        $this->assertSame(['=1+1', 'x'], $rows[4]['values']);

        $rest = iterator_to_array($file->read(2, $rows[2]['offset']));
        $this->assertSame([4], array_keys($rest), 'Reading goes on where it stopped.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fileProvider(): iterable
    {
        $rows = "Name,Note\r\nŻółw,\"two\nlines, one\"\r\n\r\n'=1+1, x \r\n";
        yield 'comma' => [$rows];
        yield 'byte order mark' => ["\xEF\xBB\xBF".$rows];
        yield 'semicolon' => ["Name;Note\nŻółw;\"two\nlines, one\"\n;\n'=1+1;x"];
        yield 'tab' => ["\xEF\xBB\xBF\"Name\"\t\"Note\"\nŻółw\t\"two\nlines, one\"\n\n'=1+1\tx"];
    }

    #[DataProvider('wrongProvider')]
    public function testFilesThatCannotBeRead(string $content, string $message): void
    {
        file_put_contents($this->path, $content);
        $this->expectExceptionObject(new ImportException($message));

        new CsvFile($this->path);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function wrongProvider(): iterable
    {
        yield 'empty' => ['', 'mautomic_crm.import.error.empty'];
        yield 'Excel' => ["PK\x03\x04abc", 'mautomic_crm.import.error.not_csv'];
        yield 'old encoding' => ["Name\nK\xb3osowski", 'mautomic_crm.import.error.encoding'];
    }
}
