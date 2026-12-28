<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskQueue;
use MauticPlugin\MautomicCrmBundle\Entity\TaskQueueItem;
use MauticPlugin\MautomicCrmBundle\Form\Type\TaskType;
use MauticPlugin\MautomicCrmBundle\Helper\MyTasks;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Helper\TaskReminder;
use MauticPlugin\MautomicCrmBundle\Model\TaskModel;
use MauticPlugin\MautomicCrmBundle\Model\TaskQueueModel;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class TaskQueueController extends AbstractStandardFormController
{
    private const NO_PROGRESS = ['completed' => [], 'skipped' => [], 'snoozed' => []];

    private TaskQueueModel $taskQueueModel;

    private TaskModel $taskModel;

    private MyTasks $myTasks;

    private RecordVisibility $visibility;

    private TaskReminder $taskReminder;

    #[Required]
    public function autowireTaskQueueController(
        TaskQueueModel $taskQueueModel,
        TaskModel $taskModel,
        MyTasks $myTasks,
        RecordVisibility $visibility,
        TaskReminder $taskReminder,
    ): void {
        $this->taskQueueModel = $taskQueueModel;
        $this->taskModel = $taskModel;
        $this->myTasks = $myTasks;
        $this->visibility = $visibility;
        $this->taskReminder = $taskReminder;
    }

    /**
     * @param array<string, mixed> $args
     * @param mixed                $action
     *
     * @return array<string, mixed>
     */
    protected function getViewArguments(array $args, $action): array
    {
        if ('index' === $action) {
            $args['viewParameters']['myTasks']    = $this->myTasks->count();
            $args['viewParameters']['wantsEmail'] = $this->taskReminder->wantsEmail($this->getCurrentUser());
        }

        $queue = $args['viewParameters']['item'] ?? null;
        if ('view' === $action && $queue instanceof TaskQueue) {
            $args['viewParameters']['queueItems'] = $this->taskQueueModel->getItemRepository()->findByQueue($queue);
        }

        return $args;
    }

    protected function getTemplateBase(): string
    {
        return '@MautomicCrm/TaskQueue';
    }

    protected function getModelName(): string
    {
        return 'mautomic_crm.task_queue';
    }

    protected function getIndexRoute(): string
    {
        return 'mautic_mautomic_crm_task_queue_index';
    }

    protected function getActionRoute(): string
    {
        return 'mautic_mautomic_crm_task_queue_action';
    }

    protected function getPermissionBase(): string
    {
        return 'mautomic_crm:tasks';
    }

    protected function getDefaultOrderColumn(): string
    {
        return 'name';
    }

    /**
     * Everyone who can view tasks can work through a shared queue.
     *
     * @param mixed $action
     * @param mixed $entity
     * @param mixed $objectId
     */
    protected function checkActionPermission($action, $entity = null, $objectId = null): bool
    {
        if ('view' === $action && $entity instanceof TaskQueue && $entity->isShared()) {
            return $this->visibility->canView('tasks');
        }

        return (bool) parent::checkActionPermission($action, $entity, $objectId);
    }

    public function indexAction(Request $request, int $page = 1): Response
    {
        return parent::indexStandard($request, $page);
    }

    public function newAction(Request $request): JsonResponse|Response
    {
        return parent::newStandard($request);
    }

    public function editAction(Request $request, int|string $objectId, bool $ignorePost = false): JsonResponse|Response
    {
        return parent::editStandard($request, $objectId, $ignorePost);
    }

    /**
     * @return array<string, mixed>|JsonResponse|RedirectResponse|Response
     */
    public function viewAction(Request $request, int|string $objectId): array|JsonResponse|RedirectResponse|Response
    {
        if (MyTasks::isQueue($objectId)) {
            return $this->viewMyQueue((string) $objectId);
        }

        return parent::viewStandard($request, $objectId, 'mautomic_crm.task_queue', 'mautomic_crm');
    }

    public function deleteAction(Request $request, int|string $objectId): JsonResponse|RedirectResponse
    {
        return parent::deleteStandard($request, $objectId);
    }

    public function focusAction(Request $request, int|string $objectId): Response
    {
        if (!$this->visibility->canView('tasks')) {
            $this->throwAccessDenied();
        }

        if (MyTasks::isQueue($objectId)) {
            return $this->focusMyQueue($request, (string) $objectId);
        }

        $queue = $this->taskQueueModel->getEntity((int) $objectId);

        if (null === $queue) {
            return $this->notFound();
        }

        if (!$this->checkActionPermission('view', $queue)) {
            $this->throwAccessDenied();
        }

        $itemRepo    = $this->taskQueueModel->getItemRepository();
        $currentItem = $itemRepo->getNextPendingItem($queue);
        $stats       = $itemRepo->getQueueStats((int) $queue->getId());
        $snoozed     = $itemRepo->countSnoozed((int) $queue->getId());

        return $this->showFocus((int) $queue->getId(), [
            'queueName' => $queue->getName(),
            'itemId'    => $currentItem?->getId(),
            'task'      => $currentItem?->getTask(),
            'stats'     => ['snoozed' => $snoozed, 'pending' => $stats['pending'] - $snoozed] + $stats,
        ]);
    }

    /**
     * Save what was chosen on the focus card, then show the next task, or the same one after a change of its reminder.
     */
    public function focusUpdateAction(Request $request, int|string $objectId): Response
    {
        if (!$this->visibility->canEdit('tasks')) {
            $this->throwAccessDenied();
        }

        if (MyTasks::isQueue($objectId)) {
            return $this->updateMyQueue($request, (string) $objectId);
        }

        $queue = $this->taskQueueModel->getEntity((int) $objectId);

        if (null === $queue) {
            return $this->notFound();
        }

        $item = $this->taskQueueModel->getItemRepository()->find((int) $request->request->get('itemId', 0));

        if (!$item instanceof TaskQueueItem || $item->getQueue()?->getId() !== $queue->getId()) {
            return $this->notFound();
        }

        $task = $item->getTask();
        if (!$this->checkActionPermission('view', $queue) || (null !== $task && !$this->visibility->canChange('tasks', $task))) {
            $this->throwAccessDenied();
        }

        $action = $request->request->get('action');

        if ('completed' === $action) {
            $this->taskQueueModel->updateItemStatus($item, 'completed');
            if (null !== $task) {
                $this->complete($task);
            }
        } elseif ('skipped' === $action) {
            $this->taskQueueModel->updateItemStatus($item, 'skipped');
        } elseif (null !== $task) {
            $this->snoozeOrRemind($request, $task);
        }

        return $this->redirectToFocus((int) $queue->getId());
    }

    /**
     * Turns emails with reminders on or off for the current user.
     */
    public function reminderEmailAction(Request $request): Response
    {
        if (!$this->visibility->canView('tasks')) {
            $this->throwAccessDenied();
        }

        if ($request->isMethod(Request::METHOD_POST)) {
            $this->taskReminder->setWantsEmail($this->getCurrentUser(), $request->request->getBoolean('wantsEmail'));
        }

        $queueId = (string) $request->request->get('queueId', '');

        return '' === $queueId ? $this->redirectToRoute($this->getIndexRoute()) : $this->redirectToFocus($queueId);
    }

    public function addTasksAction(Request $request, int|string $objectId): JsonResponse
    {
        $queue = $this->taskQueueModel->getEntity((int) $objectId);

        if (null === $queue) {
            return new JsonResponse(['success' => false, 'message' => 'Queue not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->visibility->canChange('tasks', $queue)) {
            $this->throwAccessDenied();
        }

        /** @var array<int> $taskIds */
        $taskIds = array_map('intval', (array) $request->request->all('taskIds'));

        if (empty($taskIds)) {
            return new JsonResponse(['success' => false, 'message' => 'No tasks provided'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['success' => true, 'added' => $this->taskQueueModel->addTasksToQueue($queue, $taskIds)]);
    }

    private function viewMyQueue(string $name): Response
    {
        if (!$this->visibility->canView('tasks')) {
            $this->throwAccessDenied();
        }

        return $this->delegateView([
            'viewParameters'  => ['name' => $name, 'tasks' => $this->myTasks->find($name)],
            'contentTemplate' => '@MautomicCrm/TaskQueue/my_queue.html.twig',
            'passthroughVars' => [
                'mauticContent' => 'mautomic_crm_task_queue',
                'route'         => $this->generateUrl($this->getActionRoute(), ['objectAction' => 'view', 'objectId' => $name]),
            ],
        ]);
    }

    private function focusMyQueue(Request $request, string $name): Response
    {
        if ($request->query->getBoolean('start')) {
            $this->saveProgress($request, $name, self::NO_PROGRESS);

            // Without "start" in the address, so that reloading the page doesn't start again
            return $this->redirectToFocus($name);
        }

        $progress = $this->getProgress($request, $name);
        $tasks    = $this->myTasks->find($name);
        $pending  = array_values(array_filter($tasks, static fn (Task $task): bool => !\in_array($task->getId(), $progress['skipped'], true)));

        $completed = \count($progress['completed']);
        $skipped   = \count($tasks) - \count($pending);
        // Without those that have already come back
        $snoozed   = \count(array_diff($progress['snoozed'], array_map(static fn (Task $task): ?int => $task->getId(), $tasks)));

        return $this->showFocus($name, [
            'queueName' => $this->translator->trans('mautomic_crm.my_tasks.'.$name),
            'itemId'    => ($pending[0] ?? null)?->getId(),
            'task'      => $pending[0] ?? null,
            'stats'     => [
                'total'     => $completed + $snoozed + \count($tasks),
                'completed' => $completed,
                'skipped'   => $skipped,
                'snoozed'   => $snoozed,
                'pending'   => \count($pending),
            ],
        ]);
    }

    private function updateMyQueue(Request $request, string $name): Response
    {
        $taskId = (int) $request->request->get('itemId', 0);

        // Only the user's own open tasks are in the queue. A second click on "Done" finds nothing and changes nothing.
        foreach ($this->myTasks->find($name) as $task) {
            if ($task->getId() !== $taskId) {
                continue;
            }

            $progress = $this->getProgress($request, $name);
            $action   = $request->request->get('action');

            if ('completed' === $action) {
                $this->complete($task);
                $progress['completed'][] = $taskId;
                $this->saveProgress($request, $name, $progress);
            } elseif ('skipped' === $action) {
                $progress['skipped'][] = $taskId;
                $this->saveProgress($request, $name, $progress);
            } elseif ($this->snoozeOrRemind($request, $task)) {
                $progress['snoozed'] = array_unique([...$progress['snoozed'], $taskId]);
                $this->saveProgress($request, $name, $progress);
            }
        }

        return $this->redirectToFocus($name);
    }

    /**
     * What the user has done in one of their own queues since they started it. "Skip" doesn't change the task itself.
     *
     * @return array{completed: int[], skipped: int[], snoozed: int[]}
     */
    private function getProgress(Request $request, string $name): array
    {
        return $request->getSession()->get('mautic.mautomic_crm_task_queue.my.'.$name, []) + self::NO_PROGRESS;
    }

    /**
     * @param array{completed: int[], skipped: int[], snoozed: int[]} $progress
     */
    private function saveProgress(Request $request, string $name, array $progress): void
    {
        $request->getSession()->set('mautic.mautomic_crm_task_queue.my.'.$name, $progress);
    }

    /**
     * @return bool whether the task was snoozed
     */
    private function snoozeOrRemind(Request $request, Task $task): bool
    {
        if ('reminder' === $request->request->get('action')) {
            $this->saveReminder($request, $task);
        }

        $choice = (string) $request->request->get('snooze', '');
        if ('' === $choice) {
            return false;
        }

        $until  = $this->myTasks->getSnoozeTimes()[$choice] ?? $this->myTasks->parseDate((string) $request->request->get('snoozeDate', ''));

        if (null === $until || $until <= new \DateTime()) {
            $this->addFlashMessage('mautomic_crm.task.snooze.invalid', [], 'error');

            return false;
        }

        $task->snooze($until);
        $this->taskModel->saveEntity($task);
        $this->addFlashMessage('mautomic_crm.task.snooze.done', ['%date%' => $until->format('Y-m-d H:i')]);

        return true;
    }

    private function saveReminder(Request $request, Task $task): void
    {
        $type = (string) $request->request->get('reminderType', '');

        if (Task::REMINDER_CUSTOM === $type) {
            $date = $this->myTasks->parseDate((string) $request->request->get('reminderDate', ''));
            if (null === $date) {
                $this->addFlashMessage('mautomic_crm.task.reminder.invalid', [], 'error');

                return;
            }
            $task->setReminderDate($date);
        } else {
            $task->setReminderType(isset(Task::REMINDER_OFFSETS[$type]) ? $type : null);
        }

        $this->taskModel->saveEntity($task);
        $this->addFlashMessage('mautomic_crm.task.reminder.saved');
    }

    private function getCurrentUser(): User
    {
        $user = $this->user;
        \assert($user instanceof User);

        return $user;
    }

    private function complete(Task $task): void
    {
        $task->setStatus('completed');
        $this->taskModel->saveEntity($task);
    }

    /**
     * @param int|string           $queueId    the ID of a saved queue or the name of one of the user's own queues
     * @param array<string, mixed> $parameters
     */
    private function showFocus(int|string $queueId, array $parameters): Response
    {
        return $this->delegateView([
            'viewParameters'  => [
                'queueId'         => $queueId,
                'canEdit'         => ($parameters['task'] ?? null) instanceof Task && $this->visibility->canChange('tasks', $parameters['task']),
                'snoozeTimes'     => $this->myTasks->getSnoozeTimes(),
                'reminderChoices' => TaskType::getReminderChoices(),
                'isMine'          => ($parameters['task'] ?? null)?->getOwner()?->getId() === $this->getCurrentUser()->getId(),
                'wantsEmail'      => $this->taskReminder->wantsEmail($this->getCurrentUser()),
            ] + $parameters,
            'contentTemplate' => '@MautomicCrm/TaskQueue/focus.html.twig',
            'passthroughVars' => [
                'mauticContent' => 'mautomic_crm_task_queue',
                'route'         => $this->generateUrl($this->getActionRoute(), ['objectAction' => 'focus', 'objectId' => $queueId]),
            ],
        ]);
    }

    private function redirectToFocus(int|string $queueId): RedirectResponse
    {
        return $this->redirectToRoute($this->getActionRoute(), ['objectAction' => 'focus', 'objectId' => $queueId]);
    }
}
