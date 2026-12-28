<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskRepository;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use MauticPlugin\MautomicCrmBundle\Model\TaskModel;
use MauticPlugin\MautomicCrmBundle\Model\TaskQueueModel;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class TaskController extends AbstractStandardFormController
{
    use PrefillTrait;

    private TaskModel $taskModel;

    private TaskQueueModel $taskQueueModel;

    private DealModel $dealModel;

    private RecordVisibility $visibility;

    #[Required]
    public function autowireTaskController(
        TaskModel $taskModel,
        TaskQueueModel $taskQueueModel,
        DealModel $dealModel,
        RecordVisibility $visibility,
    ): void {
        $this->taskModel = $taskModel;
        $this->taskQueueModel = $taskQueueModel;
        $this->dealModel = $dealModel;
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
            $show = $this->getShown();
            $args['viewParameters'] += ['show' => $show, 'showQuery' => TaskRepository::SHOW[0] === $show ? [] : ['show' => $show]];
            $args['passthroughVars']['route'] = $this->generateUrl($this->getIndexRoute(), ['page' => $args['viewParameters']['page']] + $args['viewParameters']['showQuery']);
        }

        return $this->keepOriginInRoute($args, $action);
    }

    /**
     * A task started from a contact leads back there, saved or not.
     *
     * @param array<string, mixed> $args
     * @param mixed                $action
     *
     * @return array<string, mixed>
     */
    protected function getPostActionRedirectArguments(array $args, $action): array
    {
        if ('index' === $action && TaskRepository::SHOW[0] !== $this->getShown()) {
            // The page in the address is behind the last one
            $args['returnUrl'] = $this->generateUrl($this->getIndexRoute(), $args['viewParameters'] + ['show' => $this->getShown()]);
        }

        $origin = 'new' === $action ? $this->getOrigin() : null;

        return null === $origin ? $args : $this->redirectArgumentsToOrigin($args, $origin);
    }

    protected function getTemplateBase(): string
    {
        return '@MautomicCrm/Task';
    }

    protected function getModelName(): string
    {
        return 'mautomic_crm.task';
    }

    protected function getIndexRoute(): string
    {
        return 'mautic_mautomic_crm_task_index';
    }

    protected function getActionRoute(): string
    {
        return 'mautic_mautomic_crm_task_action';
    }

    protected function getPermissionBase(): string
    {
        return 'mautomic_crm:tasks';
    }

    protected function getDefaultOrderColumn(): string
    {
        return 'dueDate';
    }

    /**
     * @param mixed        $start
     * @param mixed        $limit
     * @param mixed        $filter
     * @param mixed        $orderBy
     * @param mixed        $orderByDir
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    protected function getIndexItems($start, $limit, $filter, $orderBy, $orderByDir, array $args = [])
    {
        $args['taskShow'] = $this->getShown();
        $args['taskUser'] = (int) $this->user->getId();

        return parent::getIndexItems($start, $limit, $filter, $orderBy, $orderByDir, $args);
    }

    /**
     * Which tasks the list shows, as chosen in its tabs.
     */
    private function getShown(): string
    {
        $show = $this->getCurrentRequest()->query->all()['show'] ?? null;

        return \in_array($show, TaskRepository::SHOW, true) ? $show : TaskRepository::SHOW[0];
    }

    public function indexAction(Request $request, int $page = 1): Response
    {
        return parent::indexStandard($request, $page);
    }

    public function newAction(Request $request): JsonResponse|Response
    {
        $dealId = (int) $request->query->get('dealId', '0');

        if ($dealId > 0) {
            return $this->newWithDeal($request, $dealId);
        }

        return parent::newStandard($request);
    }

    public function editAction(Request $request, int|string $objectId, bool $ignorePost = false): JsonResponse|Response
    {
        $dealId = (int) $request->query->get('dealId', '0');

        if ($dealId > 0) {
            return $this->editWithDeal($request, (int) $objectId, $dealId, $ignorePost);
        }

        return parent::editStandard($request, $objectId, $ignorePost);
    }

    /**
     * @return array<string, mixed>|JsonResponse|RedirectResponse|Response
     */
    public function viewAction(Request $request, int|string $objectId): array|JsonResponse|RedirectResponse|Response
    {
        return parent::viewStandard($request, $objectId, 'mautomic_crm.task', 'mautomic_crm');
    }

    public function deleteAction(Request $request, int|string $objectId): JsonResponse|RedirectResponse
    {
        return parent::deleteStandard($request, $objectId);
    }

    public function batchDeleteAction(Request $request): JsonResponse|RedirectResponse
    {
        return parent::batchDeleteStandard($request);
    }

    public function batchAddToQueueAction(Request $request): JsonResponse|RedirectResponse|Response
    {
        $page      = $request->getSession()->get('mautic.mautomic_crm_task.page', 1);
        $returnUrl = $this->generateUrl($this->getIndexRoute(), ['page' => $page]);
        $flashes   = [];

        if ('POST' === $request->getMethod()) {
            $queueId = (int) $request->query->get('queueId', '0');
            $ids     = json_decode($request->query->get('ids', '[]'), true);

            $queue = $this->taskQueueModel->getEntity($queueId);
            if (null !== $queue && !$this->visibility->canChange('tasks', $queue)) {
                $this->throwAccessDenied();
            }

            if (null === $queue || 0 === $queueId) {
                $flashes[] = [
                    'type' => 'error',
                    'msg'  => 'mautomic_crm.task_queue.error.notfound',
                ];
            } elseif (!\is_array($ids) || 0 === \count($ids)) {
                $flashes[] = [
                    'type' => 'error',
                    'msg'  => 'mautomic_crm.task_queue.error.no_tasks',
                ];
            } else {
                $taskIds = array_map('intval', $ids);
                $added   = $this->taskQueueModel->addTasksToQueue($queue, $taskIds);

                $flashes[] = [
                    'type'    => 'notice',
                    'msg'     => 'mautomic_crm.task_queue.batch_add.success',
                    'msgVars' => [
                        '%count%' => $added,
                        '%queue%' => $queue->getName(),
                    ],
                ];
            }
        }

        return $this->postActionRedirect(
            array_merge([
                'returnUrl'       => $returnUrl,
                'viewParameters'  => ['page' => $page],
                'contentTemplate' => self::class.'::indexAction',
                'passthroughVars' => [
                    'mauticContent' => 'mautomic_crm_task',
                ],
                'flashes' => $flashes,
            ])
        );
    }

    /**
     * @return JsonResponse|RedirectResponse|Response
     */
    private function newWithDeal(Request $request, int $dealId)
    {
        if (!$this->checkActionPermission('new')) {
            $this->throwAccessDenied();
        }

        $entity = $this->taskModel->getEntity();
        \assert($entity instanceof Task);

        $deal = $this->dealModel->getEntity($dealId);
        if ($deal instanceof Deal && $this->visibility->canOpen('deals', $deal)) {
            $entity->setDeal($deal);
            if (null !== $deal->getContact()) {
                $entity->setContact($deal->getContact());
            }
        }

        $action = $this->generateUrl('mautic_mautomic_crm_task_action', [
            'objectAction' => 'new',
            'dealId'       => $dealId,
        ]);
        $form = $this->taskModel->createForm($entity, $this->formFactory, $action);

        if (Request::METHOD_POST === $request->getMethod()) {
            if (!$cancelled = $this->isFormCancelled($form)) {
                if ($this->isFormValid($form)) {
                    $this->taskModel->saveEntity($entity);

                    return $this->redirectToDeal($entity, $dealId);
                }
            }

            if ($cancelled) {
                return $this->redirectToDeal($entity, $dealId);
            }
        }

        return $this->delegateView([
            'viewParameters' => [
                'form'   => $form->createView(),
                'entity' => $entity,
            ],
            'contentTemplate' => '@MautomicCrm/Task/form.html.twig',
            'passthroughVars' => [
                'mauticContent' => 'mautomic_crm_task',
                'route'         => $action,
            ],
        ]);
    }

    /**
     * @return JsonResponse|RedirectResponse|Response
     */
    private function editWithDeal(Request $request, int $objectId, int $dealId, bool $ignorePost = false)
    {
        $entity = $this->taskModel->getEntity($objectId);

        if (null === $entity) {
            return $this->redirectToDeal(null, $dealId);
        }

        if (!$this->visibility->canChange('tasks', $entity)) {
            $this->throwAccessDenied();
        }

        $action = $this->generateUrl('mautic_mautomic_crm_task_action', [
            'objectAction' => 'edit',
            'objectId'     => $objectId,
            'dealId'       => $dealId,
        ]);
        $form = $this->taskModel->createForm($entity, $this->formFactory, $action);

        if (Request::METHOD_POST === $request->getMethod() && !$ignorePost) {
            if (!$cancelled = $this->isFormCancelled($form)) {
                if ($this->isFormValid($form)) {
                    $this->taskModel->saveEntity($entity);

                    return $this->redirectToDeal($entity, $dealId);
                }
            }

            if ($cancelled) {
                return $this->redirectToDeal($entity, $dealId);
            }
        }

        return $this->delegateView([
            'viewParameters' => [
                'form'   => $form->createView(),
                'entity' => $entity,
            ],
            'contentTemplate' => '@MautomicCrm/Task/form.html.twig',
            'passthroughVars' => [
                'mauticContent' => 'mautomic_crm_task',
                'route'         => $action,
            ],
        ]);
    }

    private function redirectToDeal(?Task $entity, int $dealId): RedirectResponse
    {
        $resolvedDealId = $dealId;

        if ($resolvedDealId < 1 && null !== $entity && null !== $entity->getDeal()) {
            $resolvedDealId = (int) $entity->getDeal()->getId();
        }

        if ($resolvedDealId > 0) {
            return $this->redirect($this->generateUrl('mautic_mautomic_crm_deal_action', [
                'objectAction' => 'view',
                'objectId'     => $resolvedDealId,
            ]));
        }

        return $this->redirect($this->generateUrl('mautic_mautomic_crm_task_index'));
    }
}
