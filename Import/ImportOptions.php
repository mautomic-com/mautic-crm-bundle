<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * How to read a file: which column is what, and what to do with values that aren't in Mautic.
 */
#[Exclude]
final readonly class ImportOptions
{
    /**
     * @param array<int, string>                             $mapping    number of the column => field, without the columns to leave out
     * @param int|null                                       $pipeline   for deals without one
     * @param string|null                                    $currency   for amounts without one
     * @param bool                                           $isDayFirst whether 03/04/2027 is the 3rd of April
     * @param array<array-key, int>                          $stages     name in the file, see key() => stage
     * @param array<array-key, int>                          $users      name in the file, see key() => user, or 0 for nobody
     * @param array<array-key, array{name: string, id: int}> $people     owners and authors in an imported file
     * @param bool                                           $isHubSpot  a step of "Move from HubSpot"
     * @param string|null                                    $timeZone   of times without one, or null for the one of the user
     */
    public function __construct(
        public array $mapping = [],
        public ?int $pipeline = null,
        public ?string $currency = null,
        public bool $isDayFirst = true,
        public array $stages = [],
        public array $users = [],
        public bool $isHubSpot = false,
        public array $people = [],
        public ?string $timeZone = null,
    ) {
    }

    public function getTimeZone(): \DateTimeZone
    {
        return new \DateTimeZone($this->timeZone ?? date_default_timezone_get());
    }

    public static function key(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        return new self(...array_intersect_key($options, get_class_vars(self::class)));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): self
    {
        return self::fromArray(array_replace($this->toArray(), $changes));
    }
}
