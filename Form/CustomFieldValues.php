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
     * Attribute of a form field with the saved value it can't show.
     */
    public const KEPT = 'mautomic_crm_kept_value';

    /**
     * Whether the field of the form can show this value. It can't after the type of the field has changed, or when an
     * older version saved whatever was typed.
     */
    public static function fits(DealField $field, string $value): bool
    {
        return match ($field->getType()) {
            'boolean'  => \in_array($value, ['0', '1'], true),
            'number'   => is_numeric($value),
            'date'     => 1 === preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) && checkdate((int) $match[2], (int) $match[3], (int) $match[1]),
            'textarea' => true,
            // A browser would join the lines
            default    => 1 !== preg_match('/[\r\n]/', $value),
        };
    }

    /**
     * @param string $value one that fits the field
     */
    public static function toForm(DealField $field, string $value): string|int|float
    {
        return match ($field->getType()) {
            'boolean' => (int) $value,
            'number'  => (float) $value,
            default   => $value,
        };
    }

    /**
     * @param string[]|null $aliases only these fields, or null for all in the form. In the second case an empty field that
     *                               couldn't show its value keeps it, because nobody has decided to delete it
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
                $value          = (string) $child->getData();
                $values[$alias] = '' === $value && null === $aliases ? (string) $child->getConfig()->getAttribute(self::KEPT, '') : $value;
            }
        }

        return $values;
    }
}
