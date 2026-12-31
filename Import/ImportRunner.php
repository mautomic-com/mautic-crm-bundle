<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Import;
use MauticPlugin\MautomicCrmBundle\Entity\ImportRepository;
use MauticPlugin\MautomicCrmBundle\Helper\DealExport;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Keeps the files of imports, tells what an import would do, and does it.
 */
class ImportRunner
{
    private const CHUNK = 500;

    private const LOCK_SECONDS = 120;

    private const KEEP_DAYS = 30;

    /** @var array<string, RecordImporter> */
    private array $importers = [];

    /**
     * @param iterable<RecordImporter> $importers
     */
    public function __construct(
        #[AutowireIterator(RecordImporter::class)]
        iterable $importers,
        private readonly Records $records,
        private readonly ImportRepository $imports,
        private readonly CoreParametersHelper $parameters,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
        foreach ($importers as $importer) {
            $this->importers[$importer->getType()] = $importer;
        }
    }

    public function getImporter(string $type): RecordImporter
    {
        return $this->importers[$type] ?? throw new \InvalidArgumentException('Unknown type '.$type);
    }

    /**
     * @throws ImportException when the file can't be read
     */
    public function add(string $type, UploadedFile $upload, ImportOptions $options, User $user): Import
    {
        $this->deleteOld();

        $file  = new CsvFile($upload->getPathname());
        $total = iterator_count($file->read());
        if (0 === $total) {
            throw new ImportException('mautomic_crm.import.error.empty');
        }

        $stored = bin2hex(random_bytes(20));
        $name   = $upload->getClientOriginalName();
        $upload->move($this->getFolder(), $stored);

        $options = $options->with(['mapping' => $this->getImporter($type)->guessMapping($file->getHeaders(), $options->isHubSpot)]);
        $import  = new Import($type, mb_substr($name, -191), $stored, $total, $options, $user);
        $this->imports->saveEntity($import);

        return $import;
    }

    public function getFile(Import $import): CsvFile
    {
        return new CsvFile($this->getPath($import));
    }

    public function hasSkippedFile(Import $import): bool
    {
        return is_file($this->getPath($import).'.skipped');
    }

    public function getSkippedPath(Import $import): string
    {
        return $this->getPath($import).'.skipped';
    }

    /**
     * @param resource|null $skipped file for the rows with errors, or null when nobody asked for them
     */
    public function preview(Import $import, $skipped = null): ImportPreview
    {
        $file     = $this->getFile($import);
        $options  = $import->getOptions();
        $importer = $this->getImporter($import->getType());
        $preview  = new ImportPreview();
        $seen     = [];
        if (null !== $skipped) {
            $this->writeSkippedHeader($skipped, $file);
        }

        foreach ($this->readChunks($file, $options, $importer, 1, 0) as $chunk) {
            foreach ($chunk as $number => ['row' => $row, 'values' => $values]) {
                $importer->check($row, $options);

                // The second row about the same record finds it already there
                $isUpdate = null !== $row->recordId || (null !== $row->key && isset($seen[$row->key]));
                if ([] === $row->errors && null !== $row->key) {
                    $seen[$row->key] = true;
                }

                $preview->add($number, $row, $isUpdate);
                if (null !== $skipped && [] !== $row->errors) {
                    $this->writeSkipped($skipped, $values, $row->errors, $file);
                }
            }
        }

        return $preview;
    }

    /**
     * Imports rows until the time is up. Call it again until it says it is done.
     *
     * @return bool false when somebody else is importing this file right now
     */
    public function run(Import $import, float $seconds): bool
    {
        if (!$this->imports->lock($import, self::LOCK_SECONDS + (int) $seconds)) {
            return false;
        }
        // Somebody else may have saved rows since it was loaded
        $this->imports->refresh($import);

        $end      = microtime(true) + $seconds;
        $file     = $this->getFile($import);
        $options  = $import->getOptions();
        $importer = $this->getImporter($import->getType());
        foreach ($this->readChunks($file, $options, $importer, $import->getPosition(), $import->getOffset(), 50) as $chunk) {
            foreach ($chunk as $number => ['row' => $row, 'values' => $values, 'offset' => $offset]) {
                $importer->check($row, $options);
                $isSaved = false;
                try {
                    if ([] === $row->errors) {
                        $importer->save($row);
                        $isSaved = true;
                    }
                } catch (\Throwable $e) {
                    $this->logger->error('CRM import '.$import->getId().', row '.$number.': '.$e->getMessage(), ['exception' => $e]);
                    $row->errors[] = $this->translator->trans('mautomic_crm.import.error.failed');
                }

                if (!$isSaved) {
                    $this->addToSkipped($import, $values, $row->errors, $file);
                }
                $this->imports->moveOn($import, $number, $offset, $isSaved ? (null === $row->recordId ? 'created' : 'updated') : 'skipped');

                if (microtime(true) >= $end || !$this->imports->canSaveMore()) {
                    $this->imports->unlock($import);
                    $this->forget($importer);

                    return true;
                }
            }
            $this->forget($importer);
        }

        $this->stop($import);

        return true;
    }

    /**
     * Ends an import that nobody can go on with; the records it has saved stay.
     */
    public function stop(Import $import): void
    {
        $this->imports->finish($import);
        (new Filesystem())->remove($this->getPath($import));
    }

    private function forget(RecordImporter $importer): void
    {
        $this->imports->forgetRecords();
        $this->records->reset();
        $importer->reset();
    }

    public function delete(Import $import): void
    {
        (new Filesystem())->remove([$this->getPath($import), $this->getSkippedPath($import)]);
        $this->imports->deleteEntity($import);
    }

    /**
     * The files have personal data, so they don't stay forever.
     */
    public function deleteOld(): void
    {
        foreach ($this->imports->findOld(new \DateTime('-'.self::KEEP_DAYS.' days')) as $import) {
            (new Filesystem())->remove([$this->getPath($import), $this->getSkippedPath($import)]);
            if (Import::STATUS_NEW === $import->getStatus()) {
                $this->imports->deleteEntity($import);
            }
        }
    }

    /**
     * @return \Generator<array<int, array{row: ImportRow, values: string[], offset: int}>> rows by number
     */
    private function readChunks(CsvFile $file, ImportOptions $options, RecordImporter $importer, int $position, int $offset, int $size = self::CHUNK): \Generator
    {
        $chunk = [];
        foreach ($file->read($position, $offset) as $number => ['values' => $values, 'offset' => $end]) {
            $byField = [];
            foreach ($options->mapping as $column => $field) {
                if ('' !== ($values[$column] ?? '')) {
                    $byField[$field] = $values[$column];
                }
            }
            $chunk[$number] = ['row' => new ImportRow($byField, $options->isHubSpot), 'values' => $values, 'offset' => $end];

            if (count($chunk) === $size) {
                $importer->load(array_column($chunk, 'row'), $options);
                yield $chunk;
                $chunk = [];
            }
        }

        if ([] !== $chunk) {
            $importer->load(array_column($chunk, 'row'), $options);
            yield $chunk;
        }
    }

    /**
     * @param string[] $values
     * @param string[] $errors
     */
    private function addToSkipped(Import $import, array $values, array $errors, CsvFile $file): void
    {
        $path   = $this->getSkippedPath($import);
        $isNew  = !is_file($path);
        $handle = fopen($path, 'a');
        if (false === $handle) {
            throw new \RuntimeException('Cannot write '.$path);
        }

        if ($isNew) {
            $this->writeSkippedHeader($handle, $file);
        }
        $this->writeSkipped($handle, $values, $errors, $file);
        fclose($handle);
    }

    /**
     * @param resource $handle
     */
    private function writeSkippedHeader($handle, CsvFile $file): void
    {
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, [...$file->getHeaders(), $this->translator->trans('mautomic_crm.import.reason')], $file->getDelimiter(), '"', '', "\r\n");
    }

    /**
     * The row as it was, and why it isn't imported, so that it can be corrected and imported again.
     *
     * @param resource $handle
     * @param string[] $values
     * @param string[] $errors
     */
    private function writeSkipped($handle, array $values, array $errors, CsvFile $file): void
    {
        $values = array_pad(array_slice($values, 0, count($file->getHeaders())), count($file->getHeaders()), '');
        $cells  = array_map(DealExport::escapeFormula(...), [...$values, implode(' ', $errors)]);
        fputcsv($handle, $cells, $file->getDelimiter(), '"', '', "\r\n");
    }

    private function getPath(Import $import): string
    {
        return $this->getFolder().'/'.$import->getStored();
    }

    private function getFolder(): string
    {
        return rtrim((string) $this->parameters->get('mautomic_crm_files_dir'), '/').'/imports';
    }
}
