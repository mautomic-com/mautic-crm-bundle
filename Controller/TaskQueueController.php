<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskQueueItem;
use MauticPlugin\MautomicCrmBundle\Helper\MyTasks;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\TaskModel;
use MauticPlugin\MautomicCrmBundle\Model\TaskQueueModel;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class TaskQueueController extends AbstractStandardFormController
{
    private TaskQueueModel $taskQueueModel;

    private TaskModel $taskModel;

    private MyTasks $myTasks;

    private RecordVisibility $visibility;

    #[Required]
    public function autowireTaskQueueController(
        TaskQueueModel $taskQueueModel,
        TaskModel $taskModel,
        MyTasks $myTasks,
        RecordVisibility $visibility,
    ): void {
        $this->taskQueueModel = $taskQueueModel;
        $this->taskModel = $taskModel;
        $this->myTasks = $myTasks;
        $this->visibility = $visibility;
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
            $args['viewParameters']['myTasks'] = $this->myTasks->count();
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

        $itemRepo    = $this->taskQueueModel->getItemRepository();
        $currentItem = $itemRepo->getNextPendingItem((int) $queue->getId());
        $stats       = $itemRepo->getQueueStats((int) $queue->getId());

        return $this->showFocus((int) $queue->getId(), [
            'queueName' => $queue->getName(),
            'itemId'    => $currentItem?->getId(),
            'task'      => $currentItem?->getTask(),
            'stats'     => $stats,
        ]);
    }

    /**
     * Save "Done" or "Skip" from the focus card, then show the next task.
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

        $action = $request->request->get('action');

        if ('completed' === $action) {
            $this->taskQueueModel->updateItemStatus($item, 'completed');
            $task = $item->getTask();
            if (null !== $task) {
                $this->complete($task);
            }
        } elseif ('skipped' === $action) {
            $this->taskQueueModel->updateItemStatus($item, 'skipped');
        }

        return $this->redirectToFocus((int) $queue->getId());
    }

    public function addTasksAction(Request $request, int|string $objectId): JsonResponse
    {
        $queue = $this->taskQueueModel->getEntity((int) $objectId);

        if (null === $queue) {
            return new JsonResponse(['success' => false, 'message' => 'Queue not found'], Response::HTTP_NOT_FOUND);
        }

        /** @var array<int> $taskIds */
        $taskIds = array_map('intval', (array) $request->request->all('taskIds'));

        if (empty($taskIds)) {
            return new JsonResponse(['success' => false, 'message' => 'No tasks provided'], Response::HTTP_BAD_REQUEST);
        }

        $this->taskQueueModel->addTasksToQueue($queue, $taskIds);

        return new JsonResponse(['success' => true, 'added' => \count($taskIds)]);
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
            $this->saveProgress($request, $name, ['completed' => [], 'skipped' => []]);

            // Without "start" in the address, so that reloading the page doesn't start again
            return $this->redirectToFocus($name);
        }

        $progress = $this->getProgress($request, $name);
        $tasks    = $this->myTasks->find($name);
        $pending  = array_values(array_filter($tasks, static fn (Task $task): bool => !\in_array($task->getId(), $progress['skipped'], true)));

        $completed = \count($progress['completed']);
        $skipped   = \count($tasks) - \count($pending);

        return $this->showFocus($name, [
            'queueName' => $this->translator->trans('mautomic_crm.my_tasks.'.$name),
            'itemId'    => ($pending[0] ?? null)?->getId(),
            'task'      => $pending[0] ?? null,
            'stats'     => [
                'total'     => $completed + \count($tasks),
                'completed' => $completed,
                'skipped'   => $skipped,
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
            }
        }

        return $this->redirectToFocus($name);
    }

    /**
     * What the user has done in one of their own queues since they started it. "Skip" doesn't change the task itself.
     *
     * @return array{completed: int[], skipped: int[]}
     */
    private function getProgress(Request $request, string $name): array
    {
        return $request->getSession()->get('mautic.mautomic_crm_task_queue.my.'.$name, ['completed' => [], 'skipped' => []]);
    }

    /**
     * @param array{completed: int[], skipped: int[]} $progress
     */
    private function saveProgress(Request $request, string $name, array $progress): void
    {
        $request->getSession()->set('mautic.mautomic_crm_task_queue.my.'.$name, $progress);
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
            'viewParameters'  => ['queueId' => $queueId, 'canEdit' => $this->visibility->canEdit('tasks')] + $parameters,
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
