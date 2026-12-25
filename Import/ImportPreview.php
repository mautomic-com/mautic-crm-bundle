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

        if ([] !== $row->errors) {
            if (++$this->failed <= self::SHOWN) {
                $this->errors[$number] = $row->errors;
            }

            return;
        }

        ++$this->{$isUpdate ? 'updated' : 'created'};
        if ([] !== $row->warnings && ++$this->warned <= self::SHOWN) {
            $this->warnings[$number] = $row->warnings;
        }
    }
}
