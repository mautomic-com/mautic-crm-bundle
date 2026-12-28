<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mcp\Tool;

use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskRepository;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Mcp\Arguments;
use MauticPlugin\MautomicCrmBundle\Mcp\Records;
use MauticPlugin\MautomicCrmBundle\Mcp\ToolInterface;

final class ListTasks implements ToolInterface
{
    public function __construct(
        private readonly TaskRepository $tasks,
        private readonly RecordVisibility $visibility,
        private readonly Records $records,
    ) {
    }

    public function getName(): string
    {
        return 'list_tasks';
    }

    public function getTitle(): string
    {
        return 'List tasks';
    }

    public function getDescription(): string
    {
        return 'Tasks of the sales team, the earliest due first. Open ones by default.';
    }

    public function getArguments(): array
    {
        return [
            'status'  => ['type' => 'string', 'enum' => ['open', 'completed', 'all'], 'description' => 'open by default.'],
            'due'     => ['type' => 'string', 'enum' => ['overdue', 'today', 'next_7_days'], 'description' => 'overdue: before now; next_7_days: today and six more days.'],
            'owner'   => ['type' => 'string', 'description' => 'Name of the owner, or "me" for the person who asks.'],
            'deal_id' => ['type' => 'integer', 'minimum' => 1],
            'limit'   => Arguments::LIMIT,
            'offset'  => Arguments::OFFSET,
        ];
    }

    public function call(array $arguments): array
    {
        $this->records->requireAccess('tasks');

        [$from, $until] = match ($arguments['due'] ?? null) {
            'overdue'     => [null, new \DateTime()],
            'today'       => [new \DateTime('today'), new \DateTime('tomorrow')],
            'next_7_days' => [new \DateTime('today'), new \DateTime('today +7 days')],
            default       => [null, null],
        };
        $status = $arguments['status'] ?? 'open';

        [$total, $tasks] = $this->tasks->search(
            array_filter([
                'status' => 'all' === $status ? null : $status,
                'from'   => $from,
                'until'  => $until,
                'owner'  => isset($arguments['owner']) ? $this->records->findOwner($arguments['owner']) : null,
                'deal'   => $arguments['deal_id'] ?? null,
            ], static fn (mixed $value): bool => null !== $value),
            $this->visibility->onlyOf('tasks'),
            $arguments['limit'] ?? 25,
            $arguments['offset'] ?? 0
        );

        return ['total' => $total, 'shown' => count($tasks), 'tasks' => array_map(fn (Task $task): array => $this->records->describeTask($task), $tasks)];
    }
}
