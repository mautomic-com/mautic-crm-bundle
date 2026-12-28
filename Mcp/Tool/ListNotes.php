<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mcp\Tool;

use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\NoteRepository;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Mcp\Arguments;
use MauticPlugin\MautomicCrmBundle\Mcp\Records;
use MauticPlugin\MautomicCrmBundle\Mcp\ToolInterface;

final class ListNotes implements ToolInterface
{
    public function __construct(
        private readonly NoteRepository $notes,
        private readonly RecordVisibility $visibility,
        private readonly Records $records,
    ) {
    }

    public function getName(): string
    {
        return 'list_notes';
    }

    public function getTitle(): string
    {
        return 'List notes';
    }

    public function getDescription(): string
    {
        return 'Notes about deals and contacts, the newest first: calls, meetings, emails and other notes. Long notes are cut; get_deal has the whole notes of a deal.';
    }

    public function getArguments(): array
    {
        return [
            'search'  => ['type' => 'string', 'description' => 'Words that are in the note, one after another.'],
            'type'    => ['type' => 'string', 'enum' => ['general', 'call', 'meeting', 'email']],
            'deal_id' => ['type' => 'integer', 'minimum' => 1],
            'since'   => ['type' => 'string', 'format' => 'date', 'description' => 'Added on this day or later.'],
            'limit'   => Arguments::LIMIT,
            'offset'  => Arguments::OFFSET,
        ];
    }

    public function call(array $arguments): array
    {
        $this->records->requireAccess('notes');

        [$total, $notes] = $this->notes->search(
            array_filter([
                'search' => $arguments['search'] ?? null,
                'type'   => $arguments['type'] ?? null,
                'deal'   => $arguments['deal_id'] ?? null,
                'since'  => isset($arguments['since']) ? new \DateTime($arguments['since']) : null,
            ], static fn (mixed $value): bool => null !== $value),
            $this->visibility->onlyOf('notes'),
            $arguments['limit'] ?? 25,
            $arguments['offset'] ?? 0
        );

        return ['total' => $total, 'shown' => count($notes), 'notes' => array_map(fn (Note $note): array => $this->records->describeNote($note), $notes)];
    }
}
