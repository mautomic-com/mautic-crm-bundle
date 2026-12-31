<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What an import would do, without doing it.
 */
#[Exclude]
final class ImportPreview
{
    /** More of them don't help anybody; the whole list can be downloaded. */
    public const SHOWN = 50;

    public int $created = 0;

    public int $updated = 0;

    public int $failed = 0;

    public int $warned = 0;

    /** Rows with an error because their deal isn't in Mautic. */
    public int $withoutDeal = 0;

    /** New deals that will be open in the first stage, because the file doesn't say where they are. */
    public int $withoutStage = 0;

    /** @var array<int, string[]> row => messages, only the first ones */
    public array $errors = [];

    /** @var array<int, string[]> row => messages, only the first ones */
    public array $warnings = [];

    /**
     * Stages and users that aren't in Mautic, and what to use instead.
     *
     * @var array<string, array<array-key, array{name: string, id: int|null, rows: int}>>
     */
    public array $choices = ['stage' => [], 'user' => []];

    /** @var array<array-key, array{name: string, id: int}> owners or authors in the file, and the users of Mautic */
    public array $people = [];

    public function getReady(): int
    {
        return $this->created + $this->updated;
    }

    public function add(int $number, ImportRow $row, bool $isUpdate): void
    {
        foreach ($row->choices as $kind => $choice) {
            $key = ImportOptions::key($choice['name']);
            $this->choices[$kind][$key] ??= $choice + ['rows' => 0];
            ++$this->choices[$kind][$key]['rows'];
        }

        if (null !== $row->person) {
            $this->people[ImportOptions::key($row->person['name'])] = $row->person;
        }

        if ([] !== $row->errors) {
            $this->withoutDeal += (int) $row->isDealMissing;
            if (++$this->failed <= self::SHOWN) {
                $this->errors[$number] = $row->errors;
            }

            return;
        }

        ++$this->{$isUpdate ? 'updated' : 'created'};
        $this->withoutStage += (int) $row->isStageMissing;
        if ([] !== $row->warnings && ++$this->warned <= self::SHOWN) {
            $this->warnings[$number] = $row->warnings;
        }
    }
}
