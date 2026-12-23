<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Filters of the pipeline board, as they are in the page address. Values that make no sense are ignored.
 */
#[Exclude]
final readonly class BoardFilters
{
    /** Expected close date, relative to today. */
    public const CLOSE_PERIODS = ['this_month', 'next_month', 'this_quarter'];

    private function __construct(
        public ?int $owner = null,
        public ?int $company = null,
        public ?string $close = null,
        public ?string $from = null,
        public ?string $to = null,
        public ?string $min = null,
        public ?string $max = null,
    ) {
    }

    /**
     * @param array<mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        $close = in_array($query['close'] ?? null, self::CLOSE_PERIODS, true) ? $query['close'] : null;

        return new self(
            self::id($query['owner'] ?? null),
            self::id($query['company'] ?? null),
            $close,
            null === $close ? self::date($query['from'] ?? null) : null,
            null === $close ? self::date($query['to'] ?? null) : null,
            self::amount($query['min'] ?? null),
            self::amount($query['max'] ?? null),
        );
    }

    /**
     * @return array<string, int|string>
     */
    public function toQuery(): array
    {
        return array_filter(get_object_vars($this), static fn (int|string|null $value): bool => null !== $value);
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

    private static function amount(mixed $value): ?string
    {
        return is_string($value) && 1 === preg_match('/^\d{1,13}(\.\d{1,2})?$/D', $value) ? $value : null;
    }
}
