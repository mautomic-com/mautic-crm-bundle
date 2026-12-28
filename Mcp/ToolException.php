<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mcp;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The question can't be answered. The message tells the assistant what to do instead.
 */
#[Exclude]
final class ToolException extends \RuntimeException
{
}
