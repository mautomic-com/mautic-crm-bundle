<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mcp;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A question an assistant can ask the CRM. Tools only read, and only what the current user may see.
 *
 * They know nothing about MCP or HTTP: arguments come in as an array and the answer goes out as an array.
 */
#[AutoconfigureTag('mautomic_crm.mcp_tool')]
interface ToolInterface
{
    public function getName(): string;

    public function getTitle(): string;

    /**
     * For the assistant: when to use the tool and what it answers.
     */
    public function getDescription(): string;

    /**
     * @return array<string, array<string, mixed>> name => JSON schema of every argument, with 'required' => true for the
     *                                             ones that must be there; see Arguments for what is supported
     */
    public function getArguments(): array;

    /**
     * @param array<string, mixed> $arguments checked against getArguments()
     *
     * @return array<string, mixed>
     *
     * @throws ToolException
     */
    public function call(array $arguments): array;
}
