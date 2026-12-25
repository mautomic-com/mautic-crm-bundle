<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use Mautic\CoreBundle\Service\FlashBag;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValueRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealFileRepository;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;
use MauticPlugin\MautomicCrmBundle\Entity\MailThreadRepository;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Form\CustomFieldValues;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealLostType;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealNewPersonType;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealPersonType;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealViewType;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Helper\DealFileStorage;
use MauticPlugin\MautomicCrmBundle\Helper\DealFilters;
use MauticPlugin\MautomicCrmBundle\Helper\DealTimeline;
use MauticPlugin\MautomicCrmBundle\Helper\DealViewTabs;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use MauticPlugin\MautomicCrmBundle\Model\TaskModel;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class DealController extends AbstractStandardFormController
{
    use PrefillTrait {
        getFormEntity as private getPrefilledEntity;
        getFormView as private getPrefilledView;
    }

    private const CLONE_PREFIX = 'mautic_';

    private DealModel $dealModel;

    private TaskModel $taskModel;

    private DealTimeline $dealTimeline;

    private DealFieldRepository $dealFieldRepository;

    private DealFieldValueRepository $dealFieldValueRepository;

    private PipelineRepository $pipelineRepository;

    private DealViewTabs $dealViewTabs;

    private RecordVisibility $recordVisibility;

    private DealFileRepository $dealFileRepository;

    private CrmSettings $crmSettings;

    private MailThreadRepository $mailThreads;

    #[Required]
    public function autowireDealController(
        DealModel $dealModel,
        TaskModel $taskModel,
        DealTimeline $dealTimeline,
        DealFieldRepository $dealFieldRepository,
        DealFieldValueRepository $dealFieldValueRepository,
        PipelineRepository $pipelineRepository,
        DealViewTabs $dealViewTabs,
        RecordVisibility $recordVisibility,
        DealFileRepository $dealFileRepository,
        CrmSettings $crmSettings,
        MailThreadRepository $mailThreads,
    ): void {
        $this->dealModel = $dealModel;
        $this->taskModel = $taskModel;
        $this->dealTimeline = $dealTimeline;
        $this->dealFieldRepository = $dealFieldRepository;
        $this->dealFieldValueRepository = $dealFieldValueRepository;
        $this->pipelineRepository = $pipelineRepository;
        $this->dealViewTabs = $dealViewTabs;
        $this->recordVisibility = $recordVisibility;
        $this->dealFileRepository = $dealFileRepository;
        $this->crmSettings = $crmSettings;
        $this->mailThreads = $mailThreads;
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
        $args['dealFilters'] = $this->getFilters()->forUser((int) $this->user->getId());

        return parent::getIndexItems($start, $limit, $filter, $orderBy, $orderByDir, $args);
    }

    private function getFilters(): DealFilters
    {
        return DealFilters::fromQuery($this->getCurrentRequest()->query->all(), $this->dealFieldRepository->getPublishedTypes());
    }

    /**
     * The filters are in the address, also after Mautic replaced only the content of the page.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function addFilterArguments(array $args): array
    {
        $filters   = $this->getFilters();
        $query     = $filters->toQuery();
        $viewId    = $this->getCurrentRequest()->query->getInt('view');
        $fields    = $this->dealFieldRepository->getPublishedFields();
        $userId = $this->recordVisibility->onlyOf('deals');
        $deals     = $this->dealModel->getRepository();

        $args['passthroughVars']['route'] = $this->generateUrl(
            $this->getIndexRoute(),
            ['page' => $args['viewParameters']['page']] + $query + ($viewId > 0 ? ['view' => $viewId] : [])
        );

        $args['viewParameters'] += [
            'dealFilters' => [
                'route'     => $this->getIndexRoute(),
                'params'    => [],
                'query'     => $query,
                'unknown'   => 'mautomic_crm.deal.filter.unknown',
                'owners'    => [DealFilters::ME => $this->translator->trans('mautomic_crm.deal.filter.me')] + $deals->getOwnerChoices(null, $userId),
                'companies' => $deals->getCompanyChoices(null, $userId),
                'sources'   => $deals->getSourceChoices($userId),
                'periods'   => DealFilters::CLOSE_PERIODS,
                'pipelines' => $this->pipelineRepository->findBy(['isPublished' => true], ['name' => 'ASC']),
                'statuses'  => DealFilters::STATUSES,
                'fields'    => $fields,
            ],
            'viewTabs' => $this->dealViewTabs->getTabs($this->user, $filters, $this->dealFieldRepository->getPublishedTypes(), $viewId),
            'viewForm' => [] === $query ? null : $this->createForm(DealViewType::class, null, [
                'action' => $this->generateUrl('mautic_mautomic_crm_deal_view_save', $query),
            ])->createView(),
        ];

        return $args;
    }

    /**
     * @param array<string, mixed> $args
     * @param mixed                $action
     *
     * @return array<string, mixed>
     */
    protected function getViewArguments(array $args, $action): array
    {
        $args = $this->keepOriginInRoute($args, $action);

        if ('index' === $action) {
            return $this->addFilterArguments($args);
        }

        if (\in_array($action, ['new', 'edit'], true)) {
            $args['viewParameters']['sources'] = $this->dealModel->getRepository()->getSourceChoices($this->recordVisibility->onlyOf('deals'));
        }

        if ('view' === $action) {
            $entity = $args['viewParameters']['item'] ?? null;
            if (null !== $entity && method_exists($entity, 'getId')) {
                /** @var \MauticPlugin\MautomicCrmBundle\Entity\TaskRepository $taskRepo */
                $taskRepo                        = $this->taskModel->getRepository();
                $tasks                           = array_filter($taskRepo->findByDeal((int) $entity->getId()), fn (Task $task): bool => $this->recordVisibility->canOpen('tasks', $task));

                $files = $this->dealFileRepository->findByDeal((int) $entity->getId());

                /** @var Deal $entity */
                $args['viewParameters']['tasks']    = array_filter($tasks, static fn (Task $task): bool => !$task->isCompleted());
                $args['viewParameters']['timeline'] = $this->dealTimeline->getEntries($entity, $tasks, $files);

                $args['viewParameters']['files']           = $files;
                $args['viewParameters']['maxFileSize']     = $this->crmSettings->getMaxFileSize();
                $args['viewParameters']['maxFileSizeText'] = DealFileStorage::formatSize($this->crmSettings->getMaxFileSize());

                $pipeline = $entity->getPipeline();
                if (null !== $pipeline) {
                    $args['viewParameters']['pipelineStages'] = $this->dealModel->getStageRepository()->getStagesByPipeline((int) $pipeline->getId());
                } else {
                    $args['viewParameters']['pipelineStages'] = [];
                }

                $canEdit = $this->recordVisibility->canChange('deals', $entity);
                if ($canEdit) {
                    $args['viewParameters']['lostForm'] = $this->createForm(DealLostType::class)->createView();

                    $args['viewParameters']['personForm'] = $this->createForm(DealPersonType::class, null, [
                        'deal'   => $entity,
                        'action' => $this->generateUrl('mautic_mautomic_crm_deal_person_add', ['dealId' => $entity->getId()]),
                    ])->createView();

                    if ($this->security->isGranted('lead:leads:create')) {
                        $args['viewParameters']['newPersonForm'] = $this->createForm(DealNewPersonType::class, null, [
                            'action' => $this->generateUrl('mautic_mautomic_crm_deal_person_new', ['dealId' => $entity->getId()]),
                        ])->createView();
                    }
                }

                $args['viewParameters']['customFields']      = $this->dealFieldRepository->getPublishedFields();
                $args['viewParameters']['customFieldValues'] = $this->dealFieldValueRepository->getValuesForDeal((int) $entity->getId());
            }
        }

        return $args;
    }

    /**
     * The form of a clone is saved under the ID "mautic_<original>", so that what isn't in the form comes from the original.
     *
     * @param mixed $action
     * @param mixed $objectId
     * @param mixed $isClone
     *
     * @return mixed
     */
    protected function getFormEntity($action, &$objectId = null, &$isClone = false)
    {
        $isOpened = \is_object($objectId);
        $entity   = $this->getPrefilledEntity($action, $objectId, $isClone);

        $pipelineId = 'new' === $action ? $this->getCurrentRequest()->query->getInt('pipelineId') : 0;
        if ($pipelineId > 0 && $entity instanceof Deal) {
            // From the board of this pipeline
            $this->dealModel->startIn($entity, $this->pipelineRepository->findOneBy(['id' => $pipelineId, 'isPublished' => true]));
        }

        if ('new' === $action && $entity instanceof Deal && !$isOpened) {
            $entity->setName(mb_substr((string) $this->getMailThread()?->getSubject(), 0, 191) ?: $entity->getName());
        }

        if ('edit' !== $action || !$isClone) {
            return $entity;
        }

        if ($isOpened) {
            $objectId = self::CLONE_PREFIX.$this->getOriginalId();

            return $entity;
        }

        $original = $this->dealModel->getEntity($this->getOriginalId());

        return $original instanceof Deal && $this->recordVisibility->canOpen('deals', $original) ? clone $original : $entity;
    }

    /**
     * The conversation in the inbox that a new deal starts from: ?threadId=123.
     */
    private function getMailThread(): ?MailThread
    {
        $threadId = $this->getCurrentRequest()->query->getInt('threadId');

        return $threadId > 0 && $this->security->isGranted('mautomic_crm:inbox:enable') ? $this->mailThreads->find($threadId) : null;
    }

    /**
     * @param mixed $action
     */
    protected function getFormView(FormInterface $form, $action): FormView
    {
        $view   = $this->getPrefilledView($form, $action);
        $thread = 'new' === $action ? $this->getMailThread() : null;

        if (null !== $thread) {
            $view->vars['action'] .= (str_contains((string) $view->vars['action'], '?') ? '&' : '?').'threadId='.$thread->getId();
        }

        return $view;
    }

    private function getOriginalId(): int
    {
        return (int) str_replace(self::CLONE_PREFIX, '', (string) $this->getCurrentRequest()->attributes->get('objectId', '0'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function getEntityFormOptions(): array
    {
        $dealId = $this->getOriginalId();

        $customFieldValues = [];
        if ($dealId > 0) {
            $customFieldValues = $this->dealFieldValueRepository->getValuesForDeal($dealId);
        }

        return ['custom_field_values' => $customFieldValues, 'ask_lost_reason' => true];
    }

    /**
     * @param mixed $entity
     * @param mixed $action
     * @param mixed $pass
     */
    protected function afterEntitySave($entity, Form $form, $action, $pass = null): void
    {
        if (!$entity instanceof Deal || null === $entity->getId()) {
            return;
        }

        $this->dealFieldValueRepository->saveValues($entity, CustomFieldValues::fromForm($form));

        $thread = 'new' === $action ? $this->getMailThread() : null;
        if (null !== $thread) {
            $thread->setDeal($entity);
            $this->mailThreads->saveEntity($thread);
        }
    }

    /**
     * A new deal opens after saving; cancelling a deal started from a contact or company leads back there.
     *
     * @param array<string, mixed> $args
     * @param mixed                $action
     *
     * @return array<string, mixed>
     */
    protected function getPostActionRedirectArguments(array $args, $action): array
    {
        if ('index' === $action) {
            // The page in the address is behind the last one
            $args['returnUrl'] = $this->generateUrl($this->getIndexRoute(), $args['viewParameters'] + $this->getFilters()->toQuery());
        }

        $origin = 'new' === $action && null === $args['entity']->getId() ? $this->getOrigin() : null;

        return null === $origin ? $args : $this->redirectArgumentsToOrigin($args, $origin);
    }

    protected function getTemplateBase(): string
    {
        return '@MautomicCrm/Deal';
    }

    protected function getModelName(): string
    {
        return 'mautomic_crm.deal';
    }

    protected function getIndexRoute(): string
    {
        return 'mautic_mautomic_crm_deal_index';
    }

    protected function getActionRoute(): string
    {
        return 'mautic_mautomic_crm_deal_action';
    }

    protected function getPermissionBase(): string
    {
        return 'mautomic_crm:deals';
    }

    public function quickStageChangeAction(Request $request, int|string $objectId): JsonResponse|RedirectResponse
    {
        $isAjax    = $request->isXmlHttpRequest();

        $deal = $this->dealModel->getEntity((int) $objectId);

        if (null === $deal) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'message' => 'Deal not found.'], Response::HTTP_NOT_FOUND);
            }

            return $this->redirect($this->generateUrl('mautic_mautomic_crm_deal_index'));
        }

        if (!$this->recordVisibility->canChange('deals', $deal)) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'message' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
            }

            return $this->redirect($this->generateUrl('mautic_mautomic_crm_deal_action', [
                'objectAction' => 'view',
                'objectId'     => $objectId,
            ]));
        }

        $stageId  = (int) $request->request->get('stageId', 0);
        $pipeline = $deal->getPipeline();

        if (null === $pipeline || 0 === $stageId) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'message' => 'Invalid stage or pipeline.'], Response::HTTP_BAD_REQUEST);
            }

            $this->addFlashMessage('mautomic_crm.deal.stage.change.invalid');

            return $this->redirect($this->generateUrl('mautic_mautomic_crm_deal_action', [
                'objectAction' => 'view',
                'objectId'     => $objectId,
            ]));
        }

        $stages     = $this->dealModel->getStageRepository()->getStagesByPipeline((int) $pipeline->getId());
        $validStage = null;
        foreach ($stages as $stage) {
            if ($stage->getId() === $stageId) {
                $validStage = $stage;
                break;
            }
        }

        if (null === $validStage) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'message' => 'Stage not found in pipeline.'], Response::HTTP_BAD_REQUEST);
            }

            $this->addFlashMessage('mautomic_crm.deal.stage.change.invalid');

            return $this->redirect($this->generateUrl('mautic_mautomic_crm_deal_action', [
                'objectAction' => 'view',
                'objectId'     => $objectId,
            ]));
        }

        // Moving between two lost stages keeps the answer
        if ('lost' === $validStage->getType() && 'lost' !== $deal->getStage()?->getType()) {
            $form = $this->createForm(DealLostType::class);
            $form->submit($request->request->all($form->getName()));

            if (!$form->isValid()) {
                $error   = $form->getErrors(true)->current();
                $message = $error instanceof FormError ? $error->getMessage() : $this->translator->trans('mautomic_crm.deal.lost_reason.required', [], 'validators');

                if ($isAjax) {
                    return new JsonResponse(['success' => false, 'message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                $this->addFlashMessage($message, [], FlashBag::LEVEL_ERROR, null);

                return $this->redirect($this->generateUrl('mautic_mautomic_crm_deal_action', [
                    'objectAction' => 'view',
                    'objectId'     => $objectId,
                ]));
            }

            $answer = $form->getData();
            $deal->setLostReason($answer['lostReason']);
            $deal->setLostComment($answer['lostComment']);
        }

        $deal->setStage($validStage);
        $this->dealModel->saveEntity($deal);

        if ($isAjax) {
            // A campaign may have moved the deal on already
            return new JsonResponse(['success' => true, 'dealId' => $deal->getId(), 'stageId' => $deal->getStage()?->getId()]);
        }

        $this->addFlashMessage('mautomic_crm.deal.stage.change.success');

        return $this->redirect($this->generateUrl('mautic_mautomic_crm_deal_action', [
            'objectAction' => 'view',
            'objectId'     => $objectId,
        ]));
    }

    public function indexAction(Request $request, int $page = 1): Response
    {
        return parent::indexStandard($request, $page);
    }

    public function newAction(Request $request): JsonResponse|Response
    {
        return parent::newStandard($request);
    }

    public function editAction(Request $request, int|string|Deal $objectId, bool $ignorePost = false): JsonResponse|Response
    {
        return parent::editStandard($request, $objectId, $ignorePost);
    }

    /**
     * @return array<string, mixed>|JsonResponse|RedirectResponse|Response
     */
    public function viewAction(Request $request, int|string $objectId): array|JsonResponse|RedirectResponse|Response
    {
        return parent::viewStandard($request, $objectId, 'mautomic_crm.deal', 'mautomic_crm');
    }

    public function cloneAction(Request $request, int|string $objectId): JsonResponse|RedirectResponse|Response
    {
        return parent::cloneStandard($request, $objectId);
    }

    public function deleteAction(Request $request, int|string $objectId): JsonResponse|RedirectResponse
    {
        return parent::deleteStandard($request, $objectId);
    }

    public function batchDeleteAction(Request $request): JsonResponse|RedirectResponse
    {
        return parent::batchDeleteStandard($request);
    }
}
