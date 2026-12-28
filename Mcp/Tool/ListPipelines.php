<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mcp\Tool;

use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Mcp\Records;
use MauticPlugin\MautomicCrmBundle\Mcp\ToolInterface;

final class ListPipelines implements ToolInterface
{
    public function __construct(
        private readonly PipelineRepository $pipelines,
        private readonly Records $records,
    ) {
    }

    public function getName(): string
    {
        return 'list_pipelines';
    }

    public function getTitle(): string
    {
        return 'List pipelines';
    }

    public function getDescription(): string
    {
        return 'Pipelines with their stages in order: type (open, won or lost), probability of winning in percent, and the time limit in days after which a deal is stuck.';
    }

    public function getArguments(): array
    {
        return [];
    }

    public function call(array $arguments): array
    {
        $this->records->requireAccess('deals');

        return ['pipelines' => array_map(static fn (Pipeline $pipeline): array => [
            'name'    => $pipeline->getName(),
            'default' => $pipeline->getIsDefault(),
            'stages'  => array_map(static fn (Stage $stage): array => Records::withoutEmpty([
                'name'        => $stage->getName(),
                'type'        => $stage->getType(),
                'probability' => $stage->getProbability(),
                'day_limit'   => $stage->getDayLimit(),
            ]), array_values($pipeline->getStages()->toArray())),
        ], $this->pipelines->findBy(['isPublished' => true], ['name' => 'ASC']))];
    }
}
