<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskRepository;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use MauticPlugin\MautomicCrmBundle\Model\TaskModel;
use Symfony\Contracts\Service\Attribute\Required;

final class TaskImporter extends RecordImporter
{
    private const COMPLETED = ['complete', 'completed', 'done', 'closed', 'yes', 'true', '1'];

    private const PRIORITIES = ['low' => 'low', 'high' => 'high', 'urgent' => 'urgent'];

    private TaskModel $taskModel;

    private TaskRepository $tasks;

    private DealModel $dealModel;

    private RecordVisibility $visibility;

    /** @var array<array-key, list<array{id: int, user: int}>> */
    private array $known = [];

    #[Required]
    public function autowireTaskImporter(TaskModel $taskModel, TaskRepository $tasks, DealModel $dealModel, RecordVisibility $visibility): void
    {
        $this->taskModel  = $taskModel;
        $this->tasks      = $tasks;
        $this->dealModel  = $dealModel;
        $this->visibility = $visibility;
    }

    public function reset(): void
    {
        $this->known = [];
    }

    public function getType(): string
    {
        return 'tasks';
    }

    public function getFields(bool $isHubSpot = false): array
    {
        return array_map($this->translator->trans(...), [
            'external_id'  => 'mautomic_crm.import.field.external_id',
            'title'        => 'mautomic_crm.task.title',
            'deal_id'      => 'mautomic_crm.import.field.deal_id',
            'deal'         => 'mautomic_crm.import.field.deal',
            'contact'      => 'mautomic_crm.import.field.contact',
            'due_date'     => 'mautomic_crm.task.due_date',
            'status'       => 'mautomic_crm.task.status',
            'completed_at' => 'mautomic_crm.import.field.completed_at',
            'priority'     => 'mautomic_crm.task.priority',
            'owner'        => 'mautomic_crm.import.field.assigned_to',
            'description'  => 'mautic.core.description',
            'created'      => 'mautic.core.created',
        ]);
    }

    public function getRequiredFields(): array
    {
        return ['title'];
    }

    protected function getAliases(): array
    {
        return [
            'external_id'  => ['record id', 'task id', 'hs object id'],
            'title'        => ['task title', 'title', 'task name', 'name', 'subject'],
            'deal_id'      => ['associated deal ids', 'associated deal id', 'deal id', 'deal ids'],
            'deal'         => ['associated deal', 'associated deals', 'deal name', 'deal'],
            'contact'      => ['associated contact', 'associated contacts', 'contact', 'contact email'],
            'due_date'     => ['due date', 'due'],
            'status'       => ['task status', 'status'],
            'completed_at' => ['completed at', 'completed date', 'completion date'],
            'priority'     => ['task priority', 'priority'],
            'owner'        => ['assigned to', 'activity assigned to', 'owner', 'task owner'],
            'description'  => ['notes', 'task notes', 'task body', 'body', 'description'],
            'created'      => ['create date', 'created', 'created at'],
        ];
    }

    public function load(array $rows, ImportOptions $options): void
    {
        $this->loadDeals($rows);
        $this->loadContacts($rows, ['contact']);
        $this->known = $this->tasks->findImported('externalId', array_values(array_map(self::getId(...), $rows)));
    }

    public function check(ImportRow $row, ImportOptions $options): void
    {
        $row->key = ImportOptions::key(self::getId($row));
        $task     = $this->known[$row->key][0] ?? null;
        if (null !== $task) {
            $row->recordId = $task['id'];
            if (!$this->visibility->isAllowed('edit', 'tasks', $task['user'])) {
                $row->errors[] = $this->trans('error.no_access');
            }
        }

        if (!$row->has('title')) {
            $row->errors[] = $this->trans('error.no_title');
        }

        foreach (['due_date', 'completed_at', 'created'] as $field) {
            $this->parseDate($row, $field, $options);
        }
        $this->findUser($row, 'owner', $options);
        $this->findDeal($row);
        $this->findContact($row);
    }

    public function save(ImportRow $row): int
    {
        $data = $row->data;
        $task = null === $row->recordId ? new Task() : $this->taskModel->getEntity($row->recordId);
        if (null === $task) {
            throw new \RuntimeException('The task was deleted in the meantime.');
        }

        if (null === $row->recordId) {
            $task->setIsPublished(true);
            $task->setDateAdded($data['created'] ?? new \DateTime());
        } elseif ($row->isHubSpot && null !== $data['created']) {
            $task->setDateAdded($data['created']);
        }

        $task->setExternalId(self::getId($row));
        $task->setTitle(mb_substr($row->get('title'), 0, 191));
        if ($row->has('description')) {
            $task->setDescription(ValueParser::text($row->get('description')));
        }
        if (null !== $data['due_date']) {
            $task->setDueDate($data['due_date']);
        }
        if ($row->has('priority')) {
            $task->setPriority(self::PRIORITIES[mb_strtolower($row->get('priority'))] ?? 'normal');
        }
        if (isset($data['owner'])) {
            $task->setOwner($this->records->getUser($data['owner']));
        }
        if (isset($data['deal'])) {
            $task->setDeal($this->dealModel->getEntity($data['deal']));
        }
        if (isset($data['contact'])) {
            $task->setContact($this->records->findContact($data['contact']) ?: null);
        }

        if ($row->has('status') || $row->has('completed_at')) {
            $isCompleted = in_array(mb_strtolower($row->get('status')), self::COMPLETED, true) || (!$row->has('status') && null !== $data['completed_at']);
            if (!$isCompleted) {
                $task->setStatus('open');
            } elseif (!$task->isCompleted() || null !== $data['completed_at']) {
                $task->completeAt($data['completed_at'] ?? min($task->getDueDate() ?? new \DateTime(), new \DateTime()), $task->getOwner());
            }
        }

        $this->taskModel->saveEntity($task);
        $this->known[(string) $row->key] = [['id' => (int) $task->getId(), 'user' => (int) $task->getPermissionUser()]];

        return (int) $task->getId();
    }

    private static function getId(ImportRow $row): string
    {
        return self::getExternalId($row, ['title', 'deal_id', 'deal', 'contact', 'due_date', 'owner', 'description']);
    }
}
