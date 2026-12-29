<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use Mautic\CoreBundle\Service\FlashBag;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealLostType;
use MauticPlugin\MautomicCrmBundle\Helper\DealFilters;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use MauticPlugin\MautomicCrmBundle\Model\PipelineModel;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class PipelineController extends AbstractStandardFormController
{
    private PipelineModel $pipelineModel;

    private DealModel $dealModel;

    private RecordVisibility $visibility;

    #[Required]
    public function autowirePipelineController(
        PipelineModel $pipelineModel,
        DealModel $dealModel,
        RecordVisibility $visibility,
    ): void {
        $this->pipelineModel = $pipelineModel;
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
        if ('view' === $action) {
            /** @var Pipeline|null $entity */
            $entity = $args['viewParameters']['item'] ?? null;

            if (null !== $entity && null !== $entity->getId()) {
                /** @var DealRepository $dealRepo */
                $dealRepo = $this->dealModel->getRepository();
                $filters  = DealFilters::forBoard($this->getCurrentRequest()->query->all());
                $deals    = $this->visibility->canView('deals') ? $dealRepo->getDealsForBoard((int) $entity->getId(), $filters, $this->visibility->onlyOf('deals')) : [];

                $boardData = [];
                foreach ($entity->getStages() as $stage) {
                    $boardData[$stage->getId()] = [
                        'stage'  => $stage,
                        'deals'  => [],
                        'count'  => 0,
                        'totals' => [],
                    ];
                }

                foreach ($deals as $deal) {
                    $stageId = $deal->getStage()?->getId();
                    if (null !== $stageId && isset($boardData[$stageId])) {
                        $boardData[$stageId]['deals'][] = $deal;
                        ++$boardData[$stageId]['count'];
                        $currency = strtoupper((string) $deal->getCurrency());
                        $boardData[$stageId]['totals'][$currency] = ($boardData[$stageId]['totals'][$currency] ?? 0.0) + (float) ($deal->getAmount() ?? '0');
                    }
                }
                foreach ($boardData as $stageId => $column) {
                    // By the code, and what has no currency last
                    uksort($column['totals'], static fn (string $a, string $b): int => ['' === $a, $a] <=> ['' === $b, $b]);
                    $boardData[$stageId]['totals'] = array_filter($column['totals'], static fn (float $total): bool => $total > 0);
                }

                $args['viewParameters']['boardData']    = $boardData;
                $args['viewParameters']['boardFilters'] = $this->getFilterArguments($entity, $dealRepo, $filters);
                $args['viewParameters']['lostForm']     = $this->createForm(DealLostType::class)->createView();

                /** @var PipelineRepository $pipelineRepo */
                $pipelineRepo                            = $this->pipelineModel->getRepository();
                $args['viewParameters']['allPipelines']  = $pipelineRepo->findBy(['isPublished' => true], ['name' => 'ASC']);
            }
        }

        return $args;
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilterArguments(Pipeline $pipeline, DealRepository $dealRepository, DealFilters $filters): array
    {
        $pipelineId = (int) $pipeline->getId();
        $userId     = (int) $this->user?->getId();
        // Someone who can't view deals gets the same as someone who has none
        $onlyOf     = $this->visibility->canView('deals') ? $this->visibility->onlyOf('deals') : 0;
        $owners     = $dealRepository->getOwnerChoices($pipelineId, $onlyOf);

        // "Only mine" also works for someone without deals in this pipeline
        if ($filters->owner === $userId) {
            $owners += [$userId => $this->user->getName()];
        }

        return [
            'route'     => $this->getActionRoute(),
            'params'    => ['objectAction' => 'view', 'objectId' => $pipelineId],
            'query'     => $filters->toQuery(),
            'unknown'   => 'mautomic_crm.deal.filter.unknown.board',
            'owners'    => $owners,
            'companies' => $dealRepository->getCompanyChoices($pipelineId, $onlyOf),
            'periods'   => DealFilters::CLOSE_PERIODS,
            'userId'    => $userId,
            'total'     => $dealRepository->countDealsForBoard($pipelineId, $onlyOf),
        ];
    }

    protected function getTemplateBase(): string
    {
        return '@MautomicCrm/Pipeline';
    }

    protected function getModelName(): string
    {
        return 'mautomic_crm.pipeline';
    }

    protected function getIndexRoute(): string
    {
        return 'mautic_mautomic_crm_pipeline_index';
    }

    protected function getActionRoute(): string
    {
        return 'mautic_mautomic_crm_pipeline_action';
    }

    protected function getPermissionBase(): string
    {
        return 'mautomic_crm:pipelines';
    }

    public function indexAction(Request $request, int $page = 1): Response
    {
        return parent::indexStandard($request, $page);
    }

    public function newAction(Request $request): JsonResponse|Response
    {
        return parent::newStandard($request);
    }

    public function editAction(Request $request, int|string|Pipeline $objectId, bool $ignorePost = false): JsonResponse|Response
    {
        return parent::editStandard($request, $objectId, $ignorePost);
    }

    /**
     * @return array<string, mixed>|JsonResponse|RedirectResponse|Response
     */
    public function viewAction(Request $request, int|string $objectId): array|JsonResponse|RedirectResponse|Response
    {
        return parent::viewStandard($request, $objectId, 'mautomic_crm.pipeline', 'mautomic_crm');
    }

    public function cloneAction(Request $request, int|string $objectId): JsonResponse|RedirectResponse|Response
    {
        return parent::cloneStandard($request, $objectId);
    }

    public function deleteAction(Request $request, int|string $objectId): JsonResponse|RedirectResponse
    {
        $pipeline = $this->pipelineModel->getEntity((int) $objectId);
        if ($request->isMethod(Request::METHOD_POST) && $pipeline instanceof Pipeline && $this->checkActionPermission('delete', $pipeline) && $this->pipelineModel->hasDeals($pipeline)) {
            $this->addFlashMessage('mautomic_crm.pipeline.has_deals', ['%name%' => $pipeline->getName()], FlashBag::LEVEL_ERROR);
            // The rest answers as after a deletion, without deleting
            $request->setMethod(Request::METHOD_GET);
        }

        return parent::deleteStandard($request, $objectId);
    }

    public function batchDeleteAction(Request $request): JsonResponse|RedirectResponse
    {
        $ids = array_map(intval(...), (array) json_decode((string) $request->query->get('ids', '[]'), true));
        foreach ($request->isMethod(Request::METHOD_POST) ? $ids : [] as $key => $id) {
            $pipeline = $this->pipelineModel->getEntity($id);
            if ($pipeline instanceof Pipeline && $this->pipelineModel->hasDeals($pipeline)) {
                $this->addFlashMessage('mautomic_crm.pipeline.has_deals', ['%name%' => $pipeline->getName()], FlashBag::LEVEL_ERROR);
                unset($ids[$key]);
            }
        }
        $request->query->set('ids', json_encode(array_values($ids), JSON_THROW_ON_ERROR));

        return parent::batchDeleteStandard($request);
    }
}
