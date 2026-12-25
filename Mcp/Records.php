<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mcp;

use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What the tools have in common: how records look in an answer, and which record a name means.
 *
 * People and companies are shown by name only. Addresses and phone numbers stay in Mautic.
 */
final class Records
{
    private const SHORT = 400;

    private const LONG = 8000;

    public function __construct(
        private readonly DealRepository $deals,
        private readonly PipelineRepository $pipelines,
        private readonly RecordVisibility $visibility,
        private readonly UserHelper $userHelper,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function requireAccess(string $group): void
    {
        if (!$this->visibility->canView($group)) {
            throw new ToolException(sprintf('This person may not see %s in the CRM.', $group));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function describeDeal(Deal $deal): array
    {
        return self::withoutEmpty([
            'id'            => $deal->getId(),
            'name'          => $deal->getName(),
            'amount'        => null === $deal->getAmount() ? null : (float) $deal->getAmount(),
            'currency'      => $deal->getCurrency(),
            'pipeline'      => $deal->getPipeline()?->getName(),
            'stage'         => $deal->getStage()?->getName(),
            'status'        => $deal->getStage()?->getType(),
            'days_in_stage' => $deal->getDaysInStage(),
            'day_limit'     => null === $deal->getDaysInStage() ? null : $deal->getStage()?->getDayLimit(),
            'stuck'         => $deal->isStuck() ? true : null,
            'close_date'    => $deal->getCloseDate()?->format('Y-m-d'),
            'closed_at'     => $deal->getClosedAt()?->format('Y-m-d'),
            'owner'         => $deal->getOwner()?->getName(),
            'company'       => $deal->getCompany()?->getName(),
            'contact'       => null === $deal->getContact() ? null : self::getContactName($deal->getContact()),
            'url'           => $this->getUrl('deal', (int) $deal->getId()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function describeTask(Task $task, bool $isLong = false): array
    {
        return self::withoutEmpty([
            'id'           => $task->getId(),
            'title'        => $task->getTitle(),
            'status'       => $task->getStatus(),
            'priority'     => $task->getPriority(),
            'due'          => self::formatTime($task->getDueDate()),
            'overdue'      => !$task->isCompleted() && null !== $task->getDueDate() && $task->getDueDate() < new \DateTime() ? true : null,
            'completed_at' => self::formatTime($task->getCompletedAt()),
            'owner'        => $task->getOwner()?->getName(),
            'deal'         => $this->mentionDeal($task->getDeal()),
            'contact'      => null === $task->getContact() ? null : self::getContactName($task->getContact()),
            'description'  => self::getText($task->getDescription(), $isLong),
            'url'          => $this->getUrl('task', (int) $task->getId()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function describeNote(Note $note, bool $isLong = false): array
    {
        return self::withoutEmpty([
            'id'       => $note->getId(),
            'type'     => $note->getType(),
            'added_at' => self::formatTime($note->getDateAdded()),
            'author'   => $note->getCreatedByUser(),
            'deal'     => $this->mentionDeal($note->getDeal()),
            'contact'  => null === $note->getContact() ? null : self::getContactName($note->getContact()),
            'text'     => self::getText($note->getText(), $isLong),
        ]);
    }

    public function findPipeline(string $name): Pipeline
    {
        /** @var Pipeline[] $pipelines */
        $pipelines = $this->pipelines->findBy(['isPublished' => true], ['name' => 'ASC']);

        return $pipelines[$this->findByName('pipeline', $name, array_map(static fn (Pipeline $pipeline): string => (string) $pipeline->getName(), $pipelines))];
    }

    public function findStage(string $name, ?Pipeline $pipeline): Stage
    {
        $stages = [];
        foreach (null === $pipeline ? $this->pipelines->findBy(['isPublished' => true], ['name' => 'ASC']) : [$pipeline] as $one) {
            array_push($stages, ...array_values($one->getStages()->toArray()));
        }

        $names = array_map(static fn (Stage $stage): string => (string) $stage->getName(), $stages);
        if (null === $pipeline && count(array_filter($names, static fn (string $other): bool => 0 === strcasecmp($other, $name))) > 1) {
            throw new ToolException(sprintf('More than one pipeline has the stage "%s". Say which pipeline, too.', $name));
        }

        return $stages[$this->findByName('stage', $name, $names)];
    }

    /**
     * @param string $name the name of a user, or "me"
     */
    public function findOwner(string $name): int
    {
        $user = $this->userHelper->getUser();
        if (0 === strcasecmp('me', $name)) {
            return (int) $user?->getId();
        }

        $owners = [(int) $user?->getId() => (string) $user?->getName()] + $this->deals->getOwnerChoices(null, $this->visibility->onlyOf('deals'));

        return (int) $this->findByName('owner', $name, $owners);
    }

    public function findCompany(string $name): int
    {
        return (int) $this->findByName('company', $name, $this->deals->getCompanyChoices(null, $this->visibility->onlyOf('deals')));
    }

    /**
     * The whole name, or a part of it that fits only one.
     *
     * @param array<int, string> $names
     */
    private function findByName(string $what, string $name, array $names): int
    {
        $same = array_filter($names, static fn (string $other): bool => 0 === strcmp(mb_strtolower($other), mb_strtolower($name)));
        if (1 === count($same)) {
            return array_key_first($same);
        }

        $similar = [] === $same ? array_filter($names, static fn (string $other): bool => str_contains(mb_strtolower($other), mb_strtolower($name))) : $same;
        if (1 === count($similar)) {
            return array_key_first($similar);
        }

        $choices = array_values(array_unique([] === $similar ? $names : $similar));

        throw new ToolException(sprintf('%s "%s". %s%s', [] === $similar ? "There is no {$what}" : "More than one {$what} fits", $name, [] === $choices ? 'There are none with deals.' : 'Choose from: '.implode(', ', array_slice($choices, 0, 30)), count($choices) > 30 ? ' and others.' : ''));
    }

    /**
     * @return array{id: int|null, name: string|null}|null null also when this person may not see the deal
     */
    private function mentionDeal(?Deal $deal): ?array
    {
        return null !== $deal && $this->visibility->canOpen('deals', $deal) ? ['id' => $deal->getId(), 'name' => $deal->getName()] : null;
    }

    private function getUrl(string $type, int $id): string
    {
        return $this->urls->generate("mautic_mautomic_crm_{$type}_action", ['objectAction' => 'view', 'objectId' => $id], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public static function getContactName(Lead $contact): string
    {
        return trim((string) $contact->getName()) ?: 'Contact #'.$contact->getId();
    }

    /**
     * In the time zone of the person.
     */
    public static function formatTime(?\DateTimeInterface $time): ?string
    {
        return $time?->format('Y-m-d H:i');
    }

    public static function getText(?string $html, bool $isLong = true): string
    {
        // Keeps paragraphs apart
        $text  = trim(html_entity_decode(strip_tags((string) preg_replace('#<(br|/p|/li|/div|/h\d)\b[^>]*>#i', "$0\n", (string) $html)), ENT_QUOTES | ENT_HTML5));
        $limit = $isLong ? self::LONG : self::SHORT;

        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit).'…' : $text;
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    public static function withoutEmpty(array $record): array
    {
        return array_filter($record, static fn (mixed $value): bool => null !== $value && '' !== $value && [] !== $value);
    }
}
