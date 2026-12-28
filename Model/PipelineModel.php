<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Model;

use Mautic\CoreBundle\Exception\DeleteEntityDependencyException;
use Mautic\CoreBundle\Model\FormModel;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Form\Type\PipelineType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends FormModel<Pipeline>
 */
class PipelineModel extends FormModel
{
    private PipelineRepository $pipelineRepository;

    private DealRepository $dealRepository;

    #[Required]
    public function autowirePipelineModel(
        PipelineRepository $pipelineRepository,
        DealRepository $dealRepository,
    ): void {
        $this->pipelineRepository = $pipelineRepository;
        $this->dealRepository = $dealRepository;
    }

    public function getActionRouteBase(): string
    {
        return 'mautomic_crm_pipeline';
    }

    public function getPermissionBase(): string
    {
        return 'mautomic_crm:pipelines';
    }

    public function getRepository(): PipelineRepository
    {
        return $this->pipelineRepository;
    }

    public function getEntity($id = null): ?Pipeline
    {
        if (null === $id) {
            return new Pipeline();
        }

        return parent::getEntity($id);
    }

    /**
     * @param Pipeline $entity
     */
    public function saveEntity($entity, $unlock = true): void
    {
        parent::saveEntity($entity, $unlock);

        if ($entity->getIsDefault()) {
            $this->pipelineRepository->clearOtherDefaults($entity);
        }
    }

    /**
     * @param Pipeline $entity
     *
     * @throws DeleteEntityDependencyException when the pipeline still has deals
     */
    public function deleteEntity($entity): void
    {
        if ($this->hasDeals($entity)) {
            throw new DeleteEntityDependencyException([$this->translator->trans('mautomic_crm.pipeline.has_deals', ['%name%' => $entity->getName()], 'flashes')]);
        }

        parent::deleteEntity($entity);
    }

    /**
     * Deals are never deleted together with their pipeline.
     */
    public function hasDeals(Pipeline $pipeline): bool
    {
        return $this->dealRepository->count(['pipeline' => $pipeline->getId()]) > 0;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createForm($entity, FormFactoryInterface $formFactory, $action = null, $options = []): \Symfony\Component\Form\FormInterface
    {
        if (!$entity instanceof Pipeline) {
            throw new MethodNotAllowedHttpException(['Pipeline']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $formFactory->create(PipelineType::class, $entity, $options);
    }

    protected function dispatchEvent($action, &$entity, $isNew = false, ?\Symfony\Contracts\EventDispatcher\Event $event = null): ?\Symfony\Contracts\EventDispatcher\Event
    {
        return null;
    }
}
