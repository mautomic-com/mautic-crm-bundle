<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What importing one row would do. Without errors it can be saved.
 */
#[Exclude]
final class ImportRow
{
    /** ID of the record to change, or null to create one. */
    public ?int $recordId = null;

    /** @var string[] why it can't be imported */
    public array $errors = [];

    /** @var string[] what will be left out */
    public array $warnings = [];

    /** @var array<string, mixed> values ready to be saved, by field */
    public array $data = [];

    /** @var array<string, array{name: string, id: int|null}> stage or user that isn't in Mautic, and what to use instead */
    public array $choices = [];

    /**
     * @param array<string, string> $values text from the file by field, without empty ones
     */
    public function __construct(public readonly array $values)
    {
    }

    public function get(string $field): string
    {
        return $this->values[$field] ?? '';
    }

    public function has(string $field): bool
    {
        return isset($this->values[$field]);
    }
}
