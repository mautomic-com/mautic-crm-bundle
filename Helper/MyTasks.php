<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\CoreBundle\Helper\UserHelper;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskRepository;

/**
 * The open tasks assigned to the current user, by the day they are due in that user's time zone.
 *
 * "Today" and "Overdue" are task queues that nobody has to keep up to date: they are read from the tasks each time.
 */
final class MyTasks
{
    public const TODAY = 'today';

    public const OVERDUE = 'overdue';

    /** The 7 days after today; shown in the widget, not a queue. */
    public const UPCOMING = 'upcoming';

    public const QUEUES = [self::TODAY, self::OVERDUE];

    public function __construct(
        private readonly TaskRepository $taskRepository,
        private readonly UserHelper $userHelper,
    ) {
    }

    public static function isQueue(int|string $name): bool
    {
        return \in_array($name, self::QUEUES, true);
    }

    /**
     * @param self::TODAY|self::OVERDUE|self::UPCOMING $name
     *
     * @return Task[] the earliest first
     */
    public function find(string $name, ?int $limit = null): array
    {
        [$from, $until] = $this->getPeriod($name);

        return $this->taskRepository->findOpenDue($this->getUserId(), $from, $until, $limit, $this->getAwakeAt($name));
    }

    /**
     * @return array{overdue: int, today: int, upcoming: int}
     */
    public function count(): array
    {
        $counts = [self::OVERDUE => 0, self::TODAY => 0, self::UPCOMING => 0];
        foreach (array_keys($counts) as $name) {
            [$from, $until] = $this->getPeriod($name);
            $counts[$name]  = $this->taskRepository->countOpenDue($this->getUserId(), $from, $until, $this->getAwakeAt($name));
        }

        return $counts;
    }

    /**
     * Midnight at the start of today, or of a day after it.
     */
    public function getDay(int $daysFromToday = 0): \DateTime
    {
        // Not DateTimeImmutable: Mautic converts only DateTime to UTC for the database
        return (new \DateTime('today', $this->getTimezone()))->modify("+{$daysFromToday} days");
    }

    /**
     * When a snoozed task can come back.
     *
     * @return array{hour: \DateTime, tomorrow: \DateTime, week: \DateTime}
     */
    public function getSnoozeTimes(): array
    {
        $now = new \DateTime('now', $this->getTimezone());

        return [
            'hour'     => $now->setTime((int) $now->format('H'), (int) $now->format('i'))->modify('+1 hour'),
            'tomorrow' => $this->getDay(1)->setTime(9, 0),
            'week'     => $this->getDay()->modify('monday next week')->setTime(9, 0),
        ];
    }

    /**
     * A date typed in by the user, in that user's time zone; null when it isn't a date.
     */
    public function parseDate(string $date): ?\DateTime
    {
        return \DateTime::createFromFormat('!Y-m-d\TH:i', $date, $this->getTimezone()) ?: null;
    }

    public function getTimezone(): \DateTimeZone
    {
        return new \DateTimeZone($this->userHelper->getUser()?->getTimezone() ?: date_default_timezone_get());
    }

    /**
     * @return array{\DateTime|null, \DateTime} from (included) and until (not included)
     */
    private function getPeriod(string $name): array
    {
        return match ($name) {
            self::OVERDUE  => [null, $this->getDay()],
            self::TODAY    => [$this->getDay(), $this->getDay(1)],
            self::UPCOMING => [$this->getDay(1), $this->getDay(8)],
            default        => throw new \InvalidArgumentException("Unknown task queue: {$name}"),
        };
    }

    /**
     * A snoozed task leaves the queues; among the tasks of the next days it is where it should be.
     */
    private function getAwakeAt(string $name): ?\DateTime
    {
        return self::isQueue($name) ? new \DateTime() : null;
    }

    private function getUserId(): int
    {
        return (int) $this->userHelper->getUser()?->getId();
    }
}
