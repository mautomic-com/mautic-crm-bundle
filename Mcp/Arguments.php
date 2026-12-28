<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mcp;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Checks arguments against the small part of JSON schema that the tools use: type, enum, minimum, maximum and date.
 */
#[Exclude]
final class Arguments
{
    public const LIMIT = ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'How many to show, 25 by default.'];

    public const OFFSET = ['type' => 'integer', 'minimum' => 0, 'description' => 'How many to skip, to see the next ones.'];

    /**
     * @param array<string, array<string, mixed>> $definitions
     *
     * @return array<string, mixed>
     */
    public static function getSchema(array $definitions): array
    {
        $required   = array_keys(array_filter($definitions, static fn (array $definition): bool => $definition['required'] ?? false));
        $properties = array_map(static fn (array $definition): array => array_diff_key($definition, ['required' => true]), $definitions);

        return ['type' => 'object']
            + ([] === $properties ? [] : ['properties' => $properties])
            + ([] === $required ? [] : ['required' => $required])
            + ['additionalProperties' => false];
    }

    /**
     * @param array<string, array<string, mixed>> $definitions
     * @param array<array-key, mixed>             $arguments
     *
     * @return array<string, mixed> without empty ones
     */
    public static function check(array $definitions, array $arguments): array
    {
        $checked = [];
        foreach ($arguments as $name => $value) {
            if (!isset($definitions[$name])) {
                throw new ToolException(sprintf('There is no argument "%s". %s', $name, [] === $definitions ? 'This tool has none.' : 'Use: '.implode(', ', array_keys($definitions)).'.'));
            }
            if (null !== $value && '' !== $value) {
                $checked[$name] = self::checkValue((string) $name, $definitions[$name], $value);
            }
        }

        foreach ($definitions as $name => $definition) {
            if (($definition['required'] ?? false) && !isset($checked[$name])) {
                throw new ToolException(sprintf('The argument "%s" is missing.', $name));
            }
        }

        return $checked;
    }

    /**
     * @param array<string, mixed> $definition
     */
    private static function checkValue(string $name, array $definition, mixed $value): mixed
    {
        // Assistants sometimes put numbers in quotes
        $value = match ($definition['type']) {
            'integer' => is_scalar($value) && !is_bool($value) ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : null,
            'number'  => is_numeric($value) ? (float) $value : null,
            'boolean' => is_bool($value) ? $value : null,
            default   => is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : null,
        };

        if (null === $value) {
            throw new ToolException(sprintf('"%s" must be of the type %s.', $name, $definition['type']));
        }
        if (isset($definition['enum']) && !in_array($value, $definition['enum'], true)) {
            throw new ToolException(sprintf('"%s" must be one of: %s.', $name, implode(', ', $definition['enum'])));
        }
        if (isset($definition['minimum']) && $value < $definition['minimum'] || isset($definition['maximum']) && $value > $definition['maximum']) {
            throw new ToolException(sprintf('"%s" must be between %s and %s.', $name, $definition['minimum'] ?? '…', $definition['maximum'] ?? '…'));
        }
        if ('date' === ($definition['format'] ?? null)) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
            if (false === $date || $date->format('Y-m-d') !== $value) {
                throw new ToolException(sprintf('"%s" must be a date like 2026-01-31.', $name));
            }
        }

        return $value;
    }
}
