<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Service\FlashBag;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\TaskModel;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * The tick next to a task, wherever tasks are listed.
 */
class TaskCompletionController extends CommonController
{
    public const CSRF_TOKEN_ID = 'mautomic_crm_task_complete';

    private TaskModel $taskModel;

    private RecordVisibility $visibility;

    #[Required]
    public function autowireTaskCompletionController(TaskModel $taskModel, RecordVisibility $visibility): void
    {
        $this->taskModel  = $taskModel;
        $this->visibility = $visibility;
    }

    /**
     * Completes an open task and opens a completed one again.
     */
    public function toggleAction(Request $request, int $taskId): RedirectResponse
    {
        $task = $this->taskModel->getEntity($taskId);
        if (null === $task) {
            throw $this->createNotFoundException();
        }

        if (!$this->visibility->canChange('tasks', $task)) {
            $this->throwAccessDenied();
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
            // What the person saw, so that two clicks don't undo each other
            $task->setStatus('completed' === $request->request->get('status') ? 'completed' : 'open');
            $this->taskModel->saveEntity($task);
            $this->addFlashMessage($task->isCompleted() ? 'mautomic_crm.task.is_completed' : 'mautomic_crm.task.is_open', ['%name%' => $task->getTitle()]);
        } else {
            $this->addFlashMessage('mautomic_crm.import.expired', [], FlashBag::LEVEL_ERROR);
        }

        return $this->redirect($this->getPreviousPage($request));
    }

    /**
     * The page with the task, when it is a page of this Mautic.
     */
    private function getPreviousPage(Request $request): string
    {
        $previous = (string) $request->headers->get('referer');

        return str_starts_with($previous, $request->getSchemeAndHttpHost().$request->getBaseUrl().'/s/')
            ? $previous
            : $this->generateUrl('mautic_mautomic_crm_task_index');
    }
}
