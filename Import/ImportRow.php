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

    /** Rows with the same key are about the same record. */
    public ?string $key = null;

    /** @var array{name: string, id: int}|null owner or author, and the user of Mautic; 0 is nobody */
    public ?array $person = null;

    /** Whether it is about a deal that isn't in Mautic. */
    public bool $isDealMissing = false;

    /** Whether it is a new deal, and the file says neither in which stage nor, in HubSpot's, that it was won or lost. */
    public bool $isStageMissing = false;

    /** @var array<string, array{name: string, id: int|null}> stage or user that isn't in Mautic, and what to use instead */
    public array $choices = [];

    /**
     * @param array<string, string> $values    text from the file by field, without empty ones
     * @param bool                  $isHubSpot a step of "Move from HubSpot": the days of creating and closing in the file also
     *                                         replace those of records that are already here
     */
    public function __construct(public readonly array $values, public readonly bool $isHubSpot = false)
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
