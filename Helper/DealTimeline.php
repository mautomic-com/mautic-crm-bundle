<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealFile;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChangeRepository;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessage;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessageRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\NoteRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Task;

/**
 * What happened to a deal: messages, notes the user may see, stage changes, completed tasks, added files and the day it
 * was created, newest first.
 */
final class DealTimeline
{
    public function __construct(
        private readonly DealStageChangeRepository $stageChangeRepository,
        private readonly NoteRepository $noteRepository,
        private readonly MailMessageRepository $messages,
        private readonly RecordVisibility $visibility,
    ) {
    }

    /**
     * @param Task[]     $tasks tasks of the deal, only the completed ones are used
     * @param DealFile[] $files
     *
     * @return list<array{type: string, date: ?\DateTimeInterface, user: ?string, item: object}>
     */
    public function getEntries(Deal $deal, array $tasks, array $files): array
    {
        $dealId  = (int) $deal->getId();
        $contact = $deal->getContact();
        $entries = [
            ...array_map(
                static fn (DealStageChange $change): array => self::entry('stage', $change->getChangedAt(), $change->getChangedByUser(), $change),
                $this->stageChangeRepository->findByDeal($dealId)
            ),
            ...array_map(
                static fn (Task $task): array => self::entry('task', $task->getCompletedAt() ?? $task->getDateModified() ?? $task->getDateAdded(), $task->getCompletedByUser(), $task),
                array_values(array_filter($tasks, static fn (Task $task): bool => $task->isCompleted()))
            ),
            ...array_map(
                static fn (Note $note): array => self::entry('note', $note->getDateAdded(), $note->getCreatedByUser(), $note),
                array_values(array_filter(
                    $this->noteRepository->findByDeal($dealId, null === $contact ? null : (int) $contact->getId()),
                    fn (Note $note): bool => $this->visibility->canOpen('notes', $note)
                ))
            ),
            ...array_map(
                static fn (DealFile $file): array => self::entry('file', $file->getAddedAt(), $file->getAddedByUser(), $file),
                $files
            ),
            ...array_map(
                static fn (MailMessage $message): array => self::entry('email', $message->getSentAt(), $message->getSentByUser(), $message),
                $this->messages->findByDeal($dealId)
            ),
            self::entry('created', $deal->getDateAdded(), $deal->getCreatedByUser(), $deal),
        ];

        // Stable, so of two entries in the same second the creation of the deal stays last
        usort($entries, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);

        return $entries;
    }

    /**
     * @return array{type: string, date: ?\DateTimeInterface, user: ?string, item: object}
     */
    private static function entry(string $type, ?\DateTimeInterface $date, ?string $user, object $item): array
    {
        return ['type' => $type, 'date' => $date, 'user' => trim((string) $user) ?: null, 'item' => $item];
    }
}
