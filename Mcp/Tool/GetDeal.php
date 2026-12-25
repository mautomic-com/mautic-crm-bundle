<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mcp\Tool;

use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValueRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealFile;
use MauticPlugin\MautomicCrmBundle\Entity\DealFileRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChangeRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\NoteRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskRepository;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Mcp\Records;
use MauticPlugin\MautomicCrmBundle\Mcp\ToolException;
use MauticPlugin\MautomicCrmBundle\Mcp\ToolInterface;

final class GetDeal implements ToolInterface
{
    private const MOST_NOTES = 30;

    public function __construct(
        private readonly DealRepository $deals,
        private readonly DealFieldRepository $fields,
        private readonly DealFieldValueRepository $fieldValues,
        private readonly DealFileRepository $files,
        private readonly DealStageChangeRepository $stageChanges,
        private readonly TaskRepository $tasks,
        private readonly NoteRepository $notes,
        private readonly RecordVisibility $visibility,
        private readonly Records $records,
    ) {
    }

    public function getName(): string
    {
        return 'get_deal';
    }

    public function getTitle(): string
    {
        return 'Read a deal';
    }

    public function getDescription(): string
    {
        return 'Everything about one deal: people, custom fields, description, tasks, newest notes, changes of stage and names of files. Find its id with list_deals.';
    }

    public function getArguments(): array
    {
        return ['id' => ['type' => 'integer', 'minimum' => 1, 'required' => true, 'description' => 'ID of the deal.']];
    }

    public function call(array $arguments): array
    {
        $this->records->requireAccess('deals');

        $id   = $arguments['id'];
        $deal = $this->deals->find($id);
        // The same answer for both, so nobody learns which deals exist
        if (!$deal instanceof Deal || !$this->visibility->canOpen('deals', $deal)) {
            throw new ToolException(sprintf('There is no deal %d, or this person may not see it.', $id));
        }

        $notes = array_values(array_filter($this->notes->findByDeal($id), fn (Note $note): bool => $this->visibility->canOpen('notes', $note)));
        $tasks = array_values(array_filter($this->tasks->findByDeal($id), fn (Task $task): bool => $this->visibility->canOpen('tasks', $task)));

        return $this->records->describeDeal($deal) + Records::withoutEmpty([
            'source'        => $deal->getSource(),
            'lost_reason'   => $deal->getLostReason()?->getName(),
            'lost_comment'  => $deal->getLostComment(),
            'created_at'    => Records::formatTime($deal->getDateAdded()),
            'description'   => Records::getText($deal->getDescription()),
            'people'        => array_map(static fn (DealContact $person): array => Records::withoutEmpty([
                'name'    => Records::getContactName($person->getContact()),
                'role'    => $person->getRole(),
                'primary' => $person->isPrimary() ? true : null,
            ]), array_values($deal->getPeople())),
            'custom_fields' => $this->getCustomFields($id),
            'tasks'         => array_map(fn (Task $task): array => $this->records->describeTask($task), $tasks),
            'notes'         => array_map(fn (Note $note): array => $this->records->describeNote($note, true), array_slice($notes, 0, self::MOST_NOTES)),
            'older_notes'   => max(0, count($notes) - self::MOST_NOTES) ?: null,
            'stage_changes' => array_map(static fn (DealStageChange $change): array => Records::withoutEmpty([
                'from' => $change->getFromName(),
                'to'   => $change->getToName(),
                'at'   => Records::formatTime($change->getChangedAt()),
                'by'   => $change->getChangedByUser(),
            ]), $this->stageChanges->findByDeal($id)),
            'files'         => array_map(static fn (DealFile $file): string => $file->getName(), $this->files->findByDeal($id)),
        ]);
    }

    /**
     * @return array<int, array{name: string, value: string}>
     */
    private function getCustomFields(int $dealId): array
    {
        $values = $this->fieldValues->getValuesForDeal($dealId);
        $fields = [];
        foreach ($this->fields->getPublishedFields() as $field) {
            $value = (string) ($values[$field->getAlias()] ?? '');
            if ('' !== $value) {
                $fields[] = [
                    'name'  => (string) $field->getLabel(),
                    'value' => 'boolean' === $field->getType() ? ('1' === $value ? 'yes' : 'no') : $value,
                ];
            }
        }

        return $fields;
    }
}
