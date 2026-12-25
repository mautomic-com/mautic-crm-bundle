<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The file or a value in it can't be used. The message is a translation key.
 */
#[Exclude]
final class ImportException extends \RuntimeException
{
    /**
     * @param array<string, string> $parameters
     */
    public function __construct(string $message, public readonly array $parameters = [])
    {
        parent::__construct($message);
    }
}
