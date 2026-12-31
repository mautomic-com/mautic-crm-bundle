<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Imports one kind of record. First load() many rows, then check() each of them; only save() changes anything.
 */
#[AutoconfigureTag]
abstract class RecordImporter implements ResetInterface
{
    public function __construct(
        protected readonly Records $records,
        protected readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Forget what was read from the database.
     */
    public function reset(): void
    {
    }

    /**
     * deals, tasks or notes, also the name of the permission group.
     */
    abstract public function getType(): string;

    /**
     * @param bool $isHubSpot with the fields that only a step of "Move from HubSpot" reads
     *
     * @return array<string, string> field => name for people
     */
    abstract public function getFields(bool $isHubSpot = false): array;

    /**
     * Fields a file can't do without.
     *
     * @return string[]
     */
    abstract public function getRequiredFields(): array;

    /**
     * Names of columns, in small letters, that mean this field: ours, and those of HubSpot.
     *
     * @return array<string, string[]>
     */
    abstract protected function getAliases(): array;

    /**
     * @param ImportRow[] $rows
     */
    abstract public function load(array $rows, ImportOptions $options): void;

    abstract public function check(ImportRow $row, ImportOptions $options): void;

    /**
     * @return int ID of the record
     */
    abstract public function save(ImportRow $row): int;

    /**
     * When several columns fit a field, the first of its names decides, not the order in the file: HubSpot sorts columns
     * by name, so "Body preview" comes before "Note body".
     *
     * @param string[] $headers
     *
     * @return array<int, string> number of the column => field, each field once
     */
    public function guessMapping(array $headers, bool $isHubSpot = false): array
    {
        $columns = [];
        foreach ($headers as $column => $header) {
            $columns[self::normalize($header)] ??= $column;
        }

        $fields = [];
        foreach ($this->getFields($isHubSpot) as $field => $name) {
            foreach ([$name, ...$this->getAliases()[$field] ?? []] as $alias) {
                $fields[self::normalize($alias)] ??= $field;
            }
        }

        $mapping = [];
        foreach ($fields as $alias => $field) {
            $column = $columns[$alias] ?? null;
            if (null !== $column && !in_array($field, $mapping, true)) {
                $mapping[$column] = $field;
            }
        }
        ksort($mapping);

        return $mapping;
    }

    private static function normalize(string $name): string
    {
        return trim((string) preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($name)));
    }

    /**
     * @param array<string, string> $parameters
     */
    protected function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans('mautomic_crm.import.'.$key, $parameters);
    }

    /**
     * @param callable(): mixed $parse
     */
    protected function parse(ImportRow $row, string $field, callable $parse): void
    {
        try {
            $row->data[$field] = $parse();
        } catch (ImportException $e) {
            $row->errors[] = $this->getFields()[$field].': '.$this->translator->trans($e->getMessage(), $e->parameters);
        }
    }

    protected function parseDate(ImportRow $row, string $field, ImportOptions $options): void
    {
        $this->parse($row, $field, static fn (): ?\DateTime => ValueParser::date($row->get($field), $options->isDayFirst, $options->getTimeZone()));
    }

    /**
     * A person who isn't a user of Mautic is no reason to leave the record out.
     */
    protected function findUser(ImportRow $row, string $field, ImportOptions $options): void
    {
        $name = $row->get($field);
        if ('' === $name) {
            return;
        }

        $chosen = $options->users[ImportOptions::key($name)] ?? null;
        $id     = $chosen ?? $this->records->findUser($name);
        if (null === $id || null !== $chosen) {
            $row->choices['user'] = ['name' => $name, 'id' => $chosen];
        }
        $row->person = ['name' => $name, 'id' => (int) $id];
        if ($id > 0) {
            $row->data[$field] = $id;
        }
    }

    /**
     * The deal of a task or a note, by its ID in the other system or, without one, by its name.
     */
    protected function findDeal(ImportRow $row): void
    {
        $ids  = ValueParser::ids($row->get('deal_id'));
        $name = $row->get('deal');
        if ([] === $ids && '' === $name) {
            return;
        }

        $found = null;
        foreach ($ids as $id) {
            $found = $this->records->findDeal('externalId', $id, 'view');
            if (is_int($found)) {
                $row->data['deal'] = $found;

                return;
            }
        }

        if (null === $found && '' !== $name) {
            $found = $this->records->findDeal('name', $name, 'view');
            if (is_int($found)) {
                $row->data['deal'] = $found;

                return;
            }
        }

        $row->isDealMissing = null === $found;
        $row->errors[]      = $this->trans(false === $found ? 'error.deal_unclear' : 'error.deal', ['%name%' => $name ?: implode(', ', $ids)]);
    }

    /**
     * @param ImportRow[] $rows
     */
    protected function loadDeals(array $rows): void
    {
        $ids   = array_merge([], ...array_map(static fn (ImportRow $row): array => ValueParser::ids($row->get('deal_id')), array_values($rows)));
        $names = array_filter(array_map(static fn (ImportRow $row): string => $row->get('deal'), $rows), static fn (string $name): bool => '' !== $name);
        $this->records->loadDeals('externalId', $ids);
        $this->records->loadDeals('name', $names);
    }

    /**
     * People of tasks and notes: the first contact that is in Mautic. When none of them is, the preview says who is missing.
     */
    protected function findContact(ImportRow $row): void
    {
        ['people' => $people, 'unknown' => $unknown] = ValueParser::people($row->get('contact'));
        $warnings                                    = [];
        foreach ($people as $email => $name) {
            $known = $this->records->findContactId((string) $email);
            if (is_int($known)) {
                $row->data['contact'] = (string) $email;

                return;
            }
            $warnings[] = $this->trans(false === $known ? 'warning.hidden' : 'warning.contact', ['%name%' => $name ?: (string) $email]);
        }
        foreach ($unknown as $name) {
            $warnings[] = $this->trans('warning.no_email', ['%name%' => $name]);
        }
        array_push($row->warnings, ...$warnings);
    }

    /**
     * @param ImportRow[] $rows
     * @param string[]    $fields
     */
    protected function loadContacts(array $rows, array $fields): void
    {
        $emails = [];
        foreach ($rows as $row) {
            foreach ($fields as $field) {
                array_push($emails, ...array_map(strval(...), array_keys(ValueParser::people($row->get($field))['people'])));
            }
        }
        $this->records->loadContacts($emails);
    }

    /**
     * Without an ID from the other system the content tells whether the record is already here.
     *
     * @param string[] $fields
     */
    protected static function getExternalId(ImportRow $row, array $fields): string
    {
        return $row->get('external_id') ?: 'row:'.sha1(implode("\n", array_map($row->get(...), $fields)));
    }
}
