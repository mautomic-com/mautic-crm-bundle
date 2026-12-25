<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form;

use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Form\FormInterface;

/**
 * Custom fields are saved as text, and the deal form has them as "cf_" and the alias.
 */
#[Exclude]
final class CustomFieldValues
{
    public const PREFIX = 'cf_';

    /**
     * What the field of the form understands. A value of another kind, saved by an older version, becomes empty.
     */
    public static function toForm(DealField $field, string $value): string|int|float|null
    {
        return match ($field->getType()) {
            'boolean' => (bool) $value ? 1 : 0,
            'number'  => is_numeric($value) ? (float) $value : null,
            'date'    => 1 === preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) && checkdate((int) $match[2], (int) $match[3], (int) $match[1]) ? $value : null,
            default   => $value,
        };
    }

    /**
     * @param string[]|null $aliases only these fields, or null for all in the form
     *
     * @return array<string, string> texts to save, by alias
     */
    public static function fromForm(FormInterface $form, ?array $aliases = null): array
    {
        $values = [];
        foreach ($form as $name => $child) {
            $name = (string) $name;
            if (!str_starts_with($name, self::PREFIX) || !$child->isSubmitted()) {
                continue;
            }

            $alias = substr($name, strlen(self::PREFIX));
            if (null === $aliases || in_array($alias, $aliases, true)) {
                $values[$alias] = (string) $child->getData();
            }
        }

        return $values;
    }
}
