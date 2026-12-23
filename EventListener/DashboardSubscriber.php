<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\DashboardBundle\Event\WidgetDetailEvent;
use Mautic\DashboardBundle\EventListener\DashboardSubscriber as MainDashboardSubscriber;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Helper\MyTasks;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;

/**
 * Adds the "My tasks" widget to Mautic's main dashboard.
 */
final class DashboardSubscriber extends MainDashboardSubscriber
{
    public const WIDGET = 'mautomic_crm.my_tasks';

    /** How many tasks the widget lists for each period; the numbers above the list count all of them. */
    private const LISTED = [MyTasks::OVERDUE => 5, MyTasks::TODAY => 10, MyTasks::UPCOMING => 5];

    /** @var string */
    protected $bundle = 'mautomic_crm';

    /** @var array<string, array<string, string>> */
    protected $types = [self::WIDGET => []];

    /** @var string[] */
    protected $permissions = ['mautomic_crm:tasks:viewown'];

    public function __construct(
        private readonly MyTasks $myTasks,
        private readonly RecordVisibility $visibility,
    ) {
    }

    public function onWidgetDetailGenerate(WidgetDetailEvent $event): void
    {
        if (self::WIDGET !== $event->getType()) {
            return;
        }

        $this->checkPermissions($event);
        if ($event->isPropagationStopped()) {
            return;
        }

        // Always read from the database: with the widget cache a completed task would stay on the list
        $rows = [];
        foreach (self::LISTED as $period => $limit) {
            foreach ($this->myTasks->find($period, $limit) as $task) {
                $rows[] = $this->getRow($task, $period);
            }
        }

        $event->setTemplateData([
            'counts' => $this->myTasks->count(),
            'rows'   => $rows,
            // The same room for the heading of the tile as in Mautic's own widgets
            'height' => (int) $event->getWidget()->getHeight() - 80,
        ]);
        $event->setTemplate('@MautomicCrm/Dashboard/my_tasks.html.twig');
        $event->stopPropagation();
    }

    /**
     * Mautic stores the data of a widget in its cache, so it can't hold entities.
     *
     * @return array{id: int, title: string, period: string, due: \DateTimeInterface|null, canOpen: bool}
     */
    private function getRow(Task $task, string $period): array
    {
        return [
            'id'      => (int) $task->getId(),
            'title'   => (string) $task->getTitle(),
            'period'  => $period,
            'due'     => $task->getDueDate(),
            'canOpen' => $this->visibility->canOpen('tasks', $task->getCreatedBy()),
        ];
    }
}
