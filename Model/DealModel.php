<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Model;

use Mautic\CoreBundle\Model\FormModel;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Event\DealEvent;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealType;
use MauticPlugin\MautomicCrmBundle\MautomicCrmEvents;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends FormModel<Deal>
 */
class DealModel extends FormModel
{
    private DealRepository $dealRepository;

    private PipelineRepository $pipelineRepository;

    private StageRepository $stageRepository;

    #[Required]
    public function autowireDealModel(
        DealRepository $dealRepository,
        PipelineRepository $pipelineRepository,
        StageRepository $stageRepository,
    ): void {
        $this->dealRepository = $dealRepository;
        $this->pipelineRepository = $pipelineRepository;
        $this->stageRepository = $stageRepository;
    }

    public function getActionRouteBase(): string
    {
        return 'mautomic_crm_deal';
    }

    public function getPermissionBase(): string
    {
        return 'mautomic_crm:deals';
    }

    public function getRepository(): DealRepository
    {
        return $this->dealRepository;
    }

    public function getEntity($id = null): ?Deal
    {
        if (null === $id) {
            $deal = new Deal();

            $deal->setOwner($this->userHelper->getUser());
            $deal->setCloseDate(new \DateTime('today'));

            $defaultPipeline = $this->pipelineRepository
                ->createQueryBuilder('p')
                ->where('p.isPublished = :published')
                ->setParameter('published', true)
                ->orderBy('p.name', 'ASC')
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();

            if ($defaultPipeline instanceof Pipeline) {
                $deal->setPipeline($defaultPipeline);

                $firstStage = $defaultPipeline->getStages()->first();
                if ($firstStage instanceof Stage) {
                    $deal->setStage($firstStage);
                }
            }

            return $deal;
        }

        return parent::getEntity($id);
    }

    public function getStageRepository(): StageRepository
    {
        return $this->stageRepository;
    }

    /**
     * @param Deal $entity
     */
    public function saveEntity($entity, $unlock = true): void
    {
        if ($entity instanceof Deal) {
            $changes  = $entity->getChanges();
            $pipeline = $entity->getPipeline();

            // A stage of the new pipeline is a deliberate choice; only a stage left over from another pipeline is reset.
            if (isset($changes['pipeline']) && null !== $pipeline && $entity->getStage()?->getPipeline()?->getId() !== $pipeline->getId()) {
                $stages = $this->getStageRepository()->getStagesByPipeline((int) $pipeline->getId());
                $entity->setStage(!empty($stages) ? $stages[0] : null);
            }

            if (null === $entity->getStage() && null !== $pipeline) {
                $firstStage = $pipeline->getStages()->first();
                if ($firstStage instanceof Stage) {
                    $entity->setStage($firstStage);
                }
            }
        }

        parent::saveEntity($entity, $unlock);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createForm($entity, FormFactoryInterface $formFactory, $action = null, $options = []): \Symfony\Component\Form\FormInterface
    {
        if (!$entity instanceof Deal) {
            throw new MethodNotAllowedHttpException(['Deal']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $formFactory->create(DealType::class, $entity, $options);
    }

    protected function dispatchEvent($action, &$entity, $isNew = false, ?Event $event = null): ?Event
    {
        if (!$entity instanceof Deal) {
            throw new MethodNotAllowedHttpException(['Deal']);
        }

        $name = match ($action) {
            'pre_save'    => MautomicCrmEvents::DEAL_PRE_SAVE,
            'post_save'   => MautomicCrmEvents::DEAL_POST_SAVE,
            'pre_delete'  => MautomicCrmEvents::DEAL_PRE_DELETE,
            'post_delete' => MautomicCrmEvents::DEAL_POST_DELETE,
            default       => null,
        };

        if (null === $name) {
            return null;
        }

        if ($this->dispatcher->hasListeners($name)) {
            if (!$event instanceof Event) {
                $event = new DealEvent($entity, $isNew);
                $event->setEntityManager($this->em);
            }

            $this->dispatcher->dispatch($event, $name);

            return $event;
        }

        return null;
    }
}
