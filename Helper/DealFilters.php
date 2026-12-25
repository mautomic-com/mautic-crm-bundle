<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Filters of the pipeline board and the deal list, as they are in the page address and in a saved view.
 * Values that make no sense are ignored.
 */
#[Exclude]
final readonly class DealFilters
{
    /** Expected close date, relative to today. */
    public const CLOSE_PERIODS = ['this_month', 'next_month', 'this_quarter', 'past'];

    public const STATUSES = ['open', 'won', 'lost'];

    /** The user who looks at the list, so that a shared view shows everyone their own deals. */
    public const ME = 'me';

    /** Deals whose source nobody knows. */
    public const UNKNOWN_SOURCE = '-';

    private const BOARD = ['owner', 'company', 'close', 'from', 'to', 'min', 'max', 'stuck'];

    /**
     * @param array<array-key, string|array<string, string>> $cf custom fields: alias => value, or from and to
     */
    private function __construct(
        public ?int $pipeline = null,
        public ?int $stage = null,
        public ?string $status = null,
        public int|string|null $owner = null,
        public ?int $company = null,
        public ?string $close = null,
        public ?string $from = null,
        public ?string $to = null,
        public ?string $min = null,
        public ?string $max = null,
        public ?string $source = null,
        public ?string $stuck = null,
        public array $cf = [],
    ) {
    }

    /**
     * @param array<mixed>             $query
     * @param array<array-key, string> $fieldTypes custom fields to filter by: alias => type
     */
    public static function fromQuery(array $query, array $fieldTypes = []): self
    {
        $close = self::oneOf($query['close'] ?? null, self::CLOSE_PERIODS);
        $owner = $query['owner'] ?? null;

        return new self(
            self::id($query['pipeline'] ?? null),
            self::id($query['stage'] ?? null),
            self::oneOf($query['status'] ?? null, self::STATUSES),
            self::ME === $owner ? self::ME : self::id($owner),
            self::id($query['company'] ?? null),
            $close,
            null === $close ? self::date($query['from'] ?? null) : null,
            null === $close ? self::date($query['to'] ?? null) : null,
            self::amount($query['min'] ?? null),
            self::amount($query['max'] ?? null),
            self::text($query['source'] ?? null),
            self::oneOf($query['stuck'] ?? null, ['1']),
            self::customFields($query['cf'] ?? null, $fieldTypes),
        );
    }

    /**
     * The board shows one pipeline with all its stages, so it has fewer filters.
     *
     * @param array<mixed> $query
     */
    public static function forBoard(array $query): self
    {
        $query = array_intersect_key($query, array_flip(self::BOARD));
        if (self::ME === ($query['owner'] ?? null)) {
            unset($query['owner']);
        }

        return self::fromQuery($query);
    }

    /**
     * The same filters with "me" replaced by the user's ID.
     */
    public function forUser(int $userId): self
    {
        return self::ME === $this->owner
            ? new self(...array_replace(get_object_vars($this), ['owner' => $userId]))
            : $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toQuery(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => null !== $value && [] !== $value);
    }

    /**
     * First and last day of the expected close date, both included.
     *
     * @return array{?string, ?string}
     */
    public function getCloseRange(\DateTimeImmutable $today = new \DateTimeImmutable('today')): array
    {
        if (null === $this->close) {
            return [$this->from, $this->to];
        }

        if ('past' === $this->close) {
            return [null, $today->modify('-1 day')->format('Y-m-d')];
        }

        $first = $today->modify('first day of this month');
        $last  = 'last day of this month';
        if ('next_month' === $this->close) {
            $first = $first->modify('+1 month');
        } elseif ('this_quarter' === $this->close) {
            $first = $first->modify(sprintf('-%d months', ((int) $first->format('n') - 1) % 3));
            $last  = 'last day of +2 months';
        }

        return [$first->format('Y-m-d'), $first->modify($last)->format('Y-m-d')];
    }

    /**
     * @param string[] $choices
     */
    private static function oneOf(mixed $value, array $choices): ?string
    {
        return in_array($value, $choices, true) ? $value : null;
    }

    private static function id(mixed $value): ?int
    {
        return is_scalar($value) ? (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null) : null;
    }

    private static function date(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return false !== $date && $date->format('Y-m-d') === $value ? $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && '' !== trim($value) ? mb_substr(trim($value), 0, 191) : null;
    }

    private static function amount(mixed $value): ?string
    {
        return is_string($value) && 1 === preg_match('/^\d{1,13}(\.\d{1,2})?$/D', $value) ? $value : null;
    }

    private static function number(mixed $value): ?string
    {
        return is_string($value) && 1 === preg_match('/^-?\d{1,13}(\.\d{1,6})?$/D', $value) ? $value : null;
    }

    /**
     * @param array<array-key, string> $fieldTypes
     *
     * @return array<array-key, string|array<string, string>>
     */
    private static function customFields(mixed $values, array $fieldTypes): array
    {
        $filters = [];
        foreach (is_array($values) ? array_intersect_key($values, $fieldTypes) : [] as $alias => $value) {
            $filters[$alias] = match ($fieldTypes[$alias]) {
                'number'  => self::range($value, self::number(...)),
                'date'    => self::range($value, self::date(...)),
                'boolean' => self::oneOf($value, ['0', '1']),
                default   => self::text($value),
            };
        }

        return array_filter($filters, static fn (string|array|null $value): bool => null !== $value && [] !== $value);
    }

    /**
     * @param \Closure(mixed): ?string $parse
     *
     * @return array<string, string>
     */
    private static function range(mixed $value, \Closure $parse): array
    {
        $value = is_array($value) ? $value : [];

        return array_filter(
            ['from' => $parse($value['from'] ?? null), 'to' => $parse($value['to'] ?? null)],
            static fn (?string $limit): bool => null !== $limit
        );
    }
}
