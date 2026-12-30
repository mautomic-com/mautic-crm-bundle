<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Turns text from a spreadsheet into amounts, dates and people. An empty text is null everywhere.
 */
#[Exclude]
final class ValueParser
{
    /**
     * Understands 1200.50, 1,200.50, 1.200,50, "1 200,50 zł" and $1,200.
     */
    public static function amount(string $text): ?string
    {
        $number = self::number($text);

        return null === $number ? null : number_format((float) $number, 2, '.', '');
    }

    /**
     * A single separator with exactly three digits behind it separates thousands: amounts have two decimals.
     *
     * @param bool $isDotDecimal whether 1.125 is a bit more than one, as in other numbers than amounts
     */
    public static function number(string $text, bool $isDotDecimal = false): ?string
    {
        if ('' === $text) {
            return null;
        }

        // Spreadsheets write large numbers as 1.2E+06
        if (1 === preg_match('/^-?\d+(?:[.,]\d+)?E[+-]?\d{1,2}$/i', $text)) {
            $text = rtrim(rtrim(number_format((float) str_replace(',', '.', $text), 6, '.', ''), '0'), '.');
        }

        $number = preg_replace('/[^\d.,\-]/', '', $text);
        if (null === $number || 1 !== preg_match('/^-?\d[\d.,]*$/', $number)) {
            throw new ImportException('mautomic_crm.import.error.amount', ['%value%' => $text]);
        }

        $dot     = strrpos($number, '.');
        $comma   = strrpos($number, ',');
        $decimal = false === $dot || false === $comma
            ? (false === $dot ? ',' : '.')
            : ($dot > $comma ? '.' : ',');
        $parts   = explode($decimal, $number);
        $hasBoth = false !== $dot && false !== $comma;
        if (count($parts) > 2 || (!$hasBoth && 2 === count($parts) && 3 === strlen($parts[1]) && '0' !== ltrim($parts[0], '-') && !($isDotDecimal && '.' === $decimal))) {
            $parts = [implode('', $parts)];
        }

        $whole  = str_replace(['.', ','], '', $parts[0]);
        $result = $whole.(isset($parts[1]) && '' !== $parts[1] ? '.'.$parts[1] : '');
        if (!is_numeric($result) || strlen(ltrim($whole, '-')) > 13) {
            throw new ImportException('mautomic_crm.import.error.amount', ['%value%' => $text]);
        }

        return $result;
    }

    /**
     * @param bool               $isDayFirst whether 03/04/2027 is the 3rd of April; dates with a year first or with dots are clear
     * @param \DateTimeZone|null $timeZone   of a time that comes without one. A day without a time stays the same day.
     */
    public static function date(string $text, bool $isDayFirst, ?\DateTimeZone $timeZone = null): ?\DateTime
    {
        if ('' === $text) {
            return null;
        }

        // Milliseconds since 1970, as HubSpot's API has it
        if (1 === preg_match('/^\d{12,13}$/', $text)) {
            return (new \DateTime('@'.intdiv((int) $text, 1000)))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        }

        $time = '(?:[T ,]+(\d{1,2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?\s*([ap]m)?\s*(Z|UTC|[+-]\d{2}:?\d{2})?)?$/i';
        if (1 === preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})'.$time, $text, $match)) {
            [$year, $month, $day] = [$match[1], $match[2], $match[3]];
        } elseif (1 === preg_match('/^(\d{1,2})([-\/.])(\d{1,2})\2(\d{4})'.$time, $text, $match)) {
            [$month, $day] = $isDayFirst || '.' === $match[2] ? [$match[3], $match[1]] : [$match[1], $match[3]];
            $year          = $match[4];
            // So that the time has the same places as above
            array_splice($match, 2, 1);
        } else {
            throw new ImportException('mautomic_crm.import.error.date', ['%value%' => $text]);
        }

        $hour = (int) ($match[4] ?? 0);
        $half = strtolower($match[7] ?? '');
        if ('' !== $half) {
            $hour = $hour % 12 + ('pm' === $half ? 12 : 0);
        }
        if (!checkdate((int) $month, (int) $day, (int) $year) || $hour > 23 || (int) ($match[5] ?? 0) > 59 || (int) $year < 1970) {
            throw new ImportException('mautomic_crm.import.error.date', ['%value%' => $text]);
        }

        $zone = $match[8] ?? '';
        if ('' !== $zone) {
            $timeZone = new \DateTimeZone('Z' === strtoupper($zone) ? 'UTC' : $zone);
        } elseif ('' === ($match[4] ?? '')) {
            $timeZone = null;
        }
        $date = new \DateTime('now', $timeZone);
        $date->setDate((int) $year, (int) $month, (int) $day)->setTime($hour, (int) ($match[5] ?? 0), (int) ($match[6] ?? 0));

        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * People separated by semicolons, or by commas or line breaks after an address: "Jane Doe (jane@example.com)",
     * "Jane Doe <jane@example.com>" or just the address. The address in brackets at the end counts, also when the name
     * is an address too.
     *
     * @return array{people: array<string, string>, unknown: string[]} name by address in small letters, and entries without
     *                                                                 an address
     */
    public static function people(string $text): array
    {
        $people  = [];
        $unknown = [];
        foreach (preg_split('/;|\R|(?<=[)>]),|,(?=[^,]*@)/u', $text) ?: [] as $entry) {
            $entry = trim($entry, " \t,");
            if ('' === $entry) {
                continue;
            }

            $address = '[^\s<>(),:]+@[^\s<>(),:]+\.[^\s<>(),:]+';
            if (1 !== preg_match('/(?<=[(<])'.$address.'(?=[)>]$)/u', $entry, $match) && 1 !== preg_match('/'.$address.'/u', $entry, $match)) {
                $unknown[] = $entry;
                continue;
            }

            $email = mb_strtolower($match[0]);
            $people[$email] ??= trim(preg_replace('/\s+/u', ' ', str_replace([$match[0], '<', '>', '(', ')'], ' ', $entry)) ?? '');
        }

        return ['people' => $people, 'unknown' => $unknown];
    }

    /**
     * IDs of records in the other system.
     *
     * @return string[]
     */
    public static function ids(string $text): array
    {
        return array_values(array_unique(array_filter(preg_split('/[;,\s]+/', $text) ?: [], static fn (string $id): bool => '' !== $id)));
    }

    /**
     * Notes from HubSpot are HTML, ours are text.
     */
    public static function text(string $text): string
    {
        if (1 !== preg_match('/<\/?[a-z][^>]*>/i', $text)) {
            return $text;
        }

        $text = preg_replace('/<br\s*\/?>|<\/(?:p|div|li|h[1-6]|tr)>/i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace(['/[ \t\x{a0}]+/u', '/ ?\n ?/', '/\n{3,}/'], [' ', "\n", "\n\n"], $text) ?? $text);
    }

    public static function isYes(string $text): bool
    {
        return in_array(mb_strtolower($text), ['1', 'yes', 'true', 'y', 'x', 'tak'], true);
    }
}
