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

        return $this->taskRepository->findOpenDue($this->getUserId(), $from, $until, $limit);
    }

    /**
     * @return array{overdue: int, today: int, upcoming: int}
     */
    public function count(): array
    {
        $counts = [self::OVERDUE => 0, self::TODAY => 0, self::UPCOMING => 0];
        foreach (array_keys($counts) as $name) {
            [$from, $until] = $this->getPeriod($name);
            $counts[$name]  = $this->taskRepository->countOpenDue($this->getUserId(), $from, $until);
        }

        return $counts;
    }

    /**
     * Midnight at the start of today, or of a day after it.
     */
    public function getDay(int $daysFromToday = 0): \DateTime
    {
        // Not DateTimeImmutable: Mautic converts only DateTime to UTC for the database
        $timezone = $this->userHelper->getUser()?->getTimezone() ?: date_default_timezone_get();

        return (new \DateTime('today', new \DateTimeZone($timezone)))->modify("+{$daysFromToday} days");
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

    private function getUserId(): int
    {
        return (int) $this->userHelper->getUser()?->getId();
    }
}
