<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Reads a CSV file from HubSpot, Excel or our own export, row by row, from any place in it.
 */
#[Exclude]
final class CsvFile
{
    private const DELIMITERS = [',', ';', "\t"];

    private const BOM = "\xEF\xBB\xBF";

    private readonly string $delimiter;

    /** @var string[] */
    private readonly array $headers;

    private readonly int $start;

    /**
     * @throws ImportException when it isn't a CSV file we can read
     */
    public function __construct(private readonly string $path)
    {
        $file = $this->open();
        $line = (string) fgets($file);
        if (str_starts_with($line, 'PK')) {
            throw new ImportException('mautomic_crm.import.error.not_csv');
        }
        if (!str_starts_with($line, self::BOM) && 1 !== preg_match('//u', (string) file_get_contents($path))) {
            throw new ImportException('mautomic_crm.import.error.encoding');
        }

        $line            = str_starts_with($line, self::BOM) ? substr($line, 3) : $line;
        $counts          = array_map(static fn (string $delimiter): int => substr_count($line, $delimiter), self::DELIMITERS);
        $this->delimiter = self::DELIMITERS[array_search(max($counts), $counts, true)];

        $this->skipBom($file);
        $headers = fgetcsv($file, null, $this->delimiter, '"', '');
        if (false === $headers || [null] === $headers || [] === array_filter($headers, static fn (?string $header): bool => '' !== trim((string) $header))) {
            throw new ImportException('mautomic_crm.import.error.empty');
        }

        $this->headers = array_map(static fn (?string $header): string => trim((string) $header), $headers);
        $this->start   = (int) ftell($file);
        fclose($file);
    }

    /**
     * @return string[] by the number of the column, from 0
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getDelimiter(): string
    {
        return $this->delimiter;
    }

    /**
     * The number of a row is the one a spreadsheet shows: the headers are in row 1.
     *
     * @param int $row    the last row that was read, 1 at the beginning
     * @param int $offset where it ended in the file, or 0 at the beginning
     *
     * @return \Generator<int, array{values: string[], offset: int}> row number => values by the number of the column, and
     *                                                               where the row ends
     */
    public function read(int $row = 1, int $offset = 0): \Generator
    {
        $file = $this->open();
        fseek($file, max($offset, $this->start));

        try {
            while (false !== ($values = fgetcsv($file, null, $this->delimiter, '"', ''))) {
                ++$row;
                $values = array_map(self::clean(...), $values);
                if ([] !== array_filter($values, static fn (string $value): bool => '' !== $value)) {
                    yield $row => ['values' => $values, 'offset' => (int) ftell($file)];
                }
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * An apostrophe before a formula is there only for spreadsheets, our export adds it too.
     */
    private static function clean(?string $value): string
    {
        $value = trim((string) $value);

        return 1 === preg_match('/^\'\s*[=+\-@]/', $value) ? substr($value, 1) : $value;
    }

    /**
     * @return resource
     */
    private function open()
    {
        $file = is_file($this->path) ? fopen($this->path, 'r') : false;
        if (false === $file) {
            throw new ImportException('mautomic_crm.import.error.missing');
        }

        return $file;
    }

    /**
     * @param resource $file
     */
    private function skipBom($file): void
    {
        rewind($file);
        if (self::BOM !== fread($file, 3)) {
            rewind($file);
        }
    }
}
