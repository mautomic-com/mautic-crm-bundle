<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\NoteRepository;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use Symfony\Contracts\Service\Attribute\Required;

final class NoteImporter extends RecordImporter
{
    private const TYPES = ['call' => 'call', 'email' => 'email', 'meeting' => 'meeting'];

    private NoteRepository $notes;

    private DealModel $dealModel;

    private RecordVisibility $visibility;

    /** @var array<array-key, list<array{id: int, user: int, deal: int}>> notes by the ID from the other system */
    private array $known = [];

    #[Required]
    public function autowireNoteImporter(NoteRepository $notes, DealModel $dealModel, RecordVisibility $visibility): void
    {
        $this->notes      = $notes;
        $this->dealModel  = $dealModel;
        $this->visibility = $visibility;
    }

    public function reset(): void
    {
        $this->known = [];
    }

    public function getType(): string
    {
        return 'notes';
    }

    public function getFields(bool $isHubSpot = false): array
    {
        return array_map($this->translator->trans(...), [
            'external_id' => 'mautomic_crm.import.field.external_id',
            'text'        => 'mautomic_crm.import.field.text',
            'deal_id'     => 'mautomic_crm.import.field.deal_id',
            'deal'        => 'mautomic_crm.import.field.deal',
            'contact'     => 'mautomic_crm.import.field.contact',
            'date'        => 'mautomic_crm.import.field.date',
            'author'      => 'mautomic_crm.import.field.author',
            'type'        => 'mautomic_crm.import.field.type',
        ]);
    }

    public function getRequiredFields(): array
    {
        return ['text'];
    }

    protected function getAliases(): array
    {
        return [
            'external_id' => ['record id', 'note id', 'engagement id', 'activity id', 'hs object id'],
            'text'        => ['note body', 'body', 'note', 'notes', 'text', 'hs note body', 'body preview'],
            'deal_id'     => ['associated deal ids', 'associated deal id', 'deal id', 'deal ids', 'deal record id'],
            'deal'        => ['associated deal', 'associated deals', 'deal name', 'deal'],
            'contact'     => ['associated contact', 'associated contacts', 'contact', 'contact email', 'email'],
            'date'        => ['activity date', 'create date', 'created', 'date', 'hs timestamp'],
            // HubSpot shows the note as written by the person it is assigned to. "Activity created by" can be a number.
            'author'      => ['activity assigned to', 'created by user id', 'activity created by', 'created by', 'author', 'owner'],
            'type'        => ['activity type', 'type', 'engagement type'],
        ];
    }

    public function load(array $rows, ImportOptions $options): void
    {
        $this->loadDeals($rows);
        $this->loadContacts($rows, ['contact']);
        $this->known = $this->notes->findImportedNotes(array_values(array_map(self::getId(...), $rows)));
    }

    public function check(ImportRow $row, ImportOptions $options): void
    {
        $row->data['text'] = ValueParser::text($row->get('text'));
        if ('' === $row->data['text']) {
            $row->errors[] = $this->trans('error.no_text');
        }

        $this->parseDate($row, 'date', $options);
        $this->findUser($row, 'author', $options);
        $this->findDeal($row);
        $this->findContact($row);
        if ([] === $row->errors && !isset($row->data['deal']) && !isset($row->data['contact'])) {
            $row->errors[] = $this->trans('error.no_deal');
        }

        // A note of several deals has a row for each of them, and becomes a note on each of them
        $deal     = $row->data['deal'] ?? 0;
        $id       = ImportOptions::key(self::getId($row));
        $row->key = $id.' '.$deal;
        foreach ($this->known[$id] ?? [] as $note) {
            if ($note['deal'] === $deal || 0 === $note['deal'] || 0 === $deal) {
                $row->recordId = $note['id'];
                if (!$this->visibility->isAllowed('edit', 'notes', $note['user'])) {
                    $row->errors[] = $this->trans('error.no_access');
                }

                break;
            }
        }
    }

    public function save(ImportRow $row): int
    {
        $data = $row->data;
        $note = null === $row->recordId ? new Note() : $this->notes->find($row->recordId);
        if (null === $note) {
            throw new \RuntimeException('The note was deleted in the meantime.');
        }

        if (null === $row->recordId) {
            $note->setIsPublished(true);
            $note->setDateAdded($data['date'] ?? new \DateTime());
        } elseif ($row->isHubSpot && null !== $data['date']) {
            $note->setDateAdded($data['date']);
        }

        $author = isset($data['author']) ? $this->records->getUser($data['author']) : null;
        if (null !== $author) {
            $note->setCreatedBy($author);
        } elseif ($row->has('author')) {
            $note->setCreatedByUser($row->get('author'));
        }

        $note->setExternalId(self::getId($row));
        $note->setText($data['text']);
        if ($row->has('type')) {
            $note->setType(self::TYPES[mb_strtolower($row->get('type'))] ?? 'general');
        }
        if (isset($data['deal'])) {
            $note->setDeal($this->dealModel->getEntity($data['deal']));
        }
        if (isset($data['contact'])) {
            $note->setContact($this->records->findContact($data['contact']) ?: null);
        }

        // Not through the model: it would make whoever imports the author of notes without one
        $this->notes->saveEntity($note);
        if (null === $row->recordId) {
            $this->known[ImportOptions::key(self::getId($row))][] = ['id' => (int) $note->getId(), 'user' => (int) $note->getCreatedBy(), 'deal' => (int) $note->getDeal()?->getId()];
        }

        return (int) $note->getId();
    }

    private static function getId(ImportRow $row): string
    {
        return self::getExternalId($row, ['text', 'deal_id', 'deal', 'contact', 'date']);
    }
}
