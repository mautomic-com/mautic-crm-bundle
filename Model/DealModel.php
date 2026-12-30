<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Model;

use Mautic\CoreBundle\Model\FormModel;
use Mautic\CoreBundle\Model\GlobalSearchInterface;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChangeRepository;
use MauticPlugin\MautomicCrmBundle\Entity\NoteRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Event\DealEvent;
use MauticPlugin\MautomicCrmBundle\Event\DealStageChangedEvent;
use MauticPlugin\MautomicCrmBundle\Event\DealStageEnteredEvent;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealType;
use MauticPlugin\MautomicCrmBundle\Helper\DealFileStorage;
use MauticPlugin\MautomicCrmBundle\Helper\DealSource;
use MauticPlugin\MautomicCrmBundle\MautomicCrmEvents;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends FormModel<Deal>
 */
class DealModel extends FormModel implements GlobalSearchInterface
{
    private DealRepository $dealRepository;

    private PipelineRepository $pipelineRepository;

    private StageRepository $stageRepository;

    private DealStageChangeRepository $stageChangeRepository;

    private DealFileStorage $fileStorage;

    private DealSource $dealSource;

    private NoteRepository $noteRepository;

    /** An import copies what has already happened, so nothing starts because of it */
    private bool $isImport = false;

    private ?\DateTimeInterface $importedStageSince = null;

    /** Set while a campaign saves a deal */
    private ?string $campaignName = null;

    #[Required]
    public function autowireDealModel(
        DealRepository $dealRepository,
        PipelineRepository $pipelineRepository,
        StageRepository $stageRepository,
        DealStageChangeRepository $stageChangeRepository,
        DealFileStorage $fileStorage,
        DealSource $dealSource,
        NoteRepository $noteRepository,
    ): void {
        $this->dealRepository = $dealRepository;
        $this->pipelineRepository = $pipelineRepository;
        $this->stageRepository = $stageRepository;
        $this->stageChangeRepository = $stageChangeRepository;
        $this->fileStorage = $fileStorage;
        $this->dealSource = $dealSource;
        $this->noteRepository = $noteRepository;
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
            $deal->setCurrency($this->dealRepository->getUsualCurrency());
            $this->startIn($deal, $this->pipelineRepository->getDefaultPipeline());

            return $deal;
        }

        return parent::getEntity($id);
    }

    /**
     * Puts a new deal in the first stage of the pipeline.
     */
    public function startIn(Deal $deal, ?Pipeline $pipeline): void
    {
        if (null === $pipeline) {
            return;
        }

        $firstStage = $pipeline->getStages()->first();
        $deal->setPipeline($pipeline);
        $deal->setStage($firstStage instanceof Stage ? $firstStage : null);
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
        $stageChange  = null;
        $isNew        = null === $entity->getId();
        $isByCampaign = null !== $this->campaignName;
        if ($entity instanceof Deal) {
            $changes  = $entity->getChanges();
            $pipeline = $entity->getPipeline();

            // A stage of the new pipeline is a deliberate choice; only a stage left over from another pipeline is reset.
            if (isset($changes['pipeline']) && null !== $pipeline && $entity->getStage()?->getPipeline()?->getId() !== $pipeline->getId()) {
                $stages = $this->getStageRepository()->getStagesByPipeline((int) $pipeline->getId());
                $entity->setStage(!empty($stages) ? $stages[0] : null);
            } elseif (isset($changes['stage']) && null !== $entity->getStage()?->getPipeline()) {
                // Only the stage was chosen, and it belongs to one pipeline
                $entity->setPipeline($entity->getStage()->getPipeline());
                $pipeline = $entity->getPipeline();
            }

            if (null === $entity->getStage() && null !== $pipeline) {
                $firstStage = $pipeline->getStages()->first();
                if ($firstStage instanceof Stage) {
                    $entity->setStage($firstStage);
                }
            }

            $clearedPrimary = $entity->getClearedPrimary();
            if (null !== $clearedPrimary) {
                $this->takeOffDeal($entity, $clearedPrimary);
            }

            if ($isNew && !$this->isImport && null === $entity->getSource()) {
                $entity->setSource($this->dealSource->detect($entity->getContact(), $this->campaignName));
            }

            $now = new \DateTime();
            $entity->updateClosing($now);
            $since       = null === $this->importedStageSince ? $now : min($this->importedStageSince, $now);
            // It can't leave a stage before it came there
            $stageChange = $this->recordStageChange($entity, max($since, $entity->getStageSince() ?? $since));
            if (null !== $stageChange || null !== $this->importedStageSince || null === $entity->getStageSince()) {
                $entity->setStageSince($since);
            }
        }

        parent::saveEntity($entity, $unlock);

        if ($this->isImport) {
            return;
        }

        $stage = $entity->getStage();
        if (null !== $stage && ($isNew || null !== $stageChange)) {
            // First, so a campaign that starts here can already react to this change
            $this->dispatcher->dispatch(new DealStageEnteredEvent($entity, $stage, $isByCampaign), MautomicCrmEvents::DEAL_STAGE_ENTERED);
        }

        if (null !== $stageChange) {
            $this->dispatcher->dispatch(new DealStageChangedEvent($stageChange), MautomicCrmEvents::DEAL_STAGE_CHANGED);
        }
    }

    /**
     * Saves a deal from a file: no campaign starts, and its source stays unknown when the file doesn't say.
     *
     * @param \DateTimeInterface|null $stageSince when the deal came to its stage in the other system
     */
    public function saveImported(Deal $deal, ?\DateTimeInterface $stageSince = null): void
    {
        $this->isImport           = true;
        $this->importedStageSince = $stageSince;
        try {
            $this->saveEntity($deal);
        } finally {
            $this->isImport           = false;
            $this->importedStageSince = null;
        }
    }

    /**
     * The files of a deal go with it, and so do the notes that no page would show any more.
     *
     * @param Deal $entity
     */
    public function deleteEntity($entity): void
    {
        $id    = (int) $entity->getId();
        $notes = $this->noteRepository->findOnlyOnDeals([$id]);
        parent::deleteEntity($entity);
        $this->fileStorage->deleteOfDeal($id);
        $this->noteRepository->deleteByIds($notes);
    }

    /**
     * @param mixed[] $ids
     *
     * @return mixed[]
     */
    public function deleteEntities($ids): array
    {
        $notes = [];
        foreach ($ids as $id) {
            $notes[(int) $id] = $this->noteRepository->findOnlyOnDeals([(int) $id]);
        }

        $deleted = parent::deleteEntities($ids);
        foreach (array_keys($deleted) as $id) {
            $this->fileStorage->deleteOfDeal((int) $id);
            $this->noteRepository->deleteByIds($notes[(int) $id]);
        }

        return $deleted;
    }

    /**
     * Every change goes through here: the board, the forms, the API and campaigns.
     */
    private function recordStageChange(Deal $deal, \DateTimeInterface $now): ?DealStageChange
    {
        $from = null === $deal->getId() ? null : $this->em->getUnitOfWork()->getOriginalEntityData($deal)['stage'] ?? null;
        $to   = $deal->getStage();

        if (!$from instanceof Stage || null === $to || $from->getId() === $to->getId()) {
            return null;
        }

        $change = new DealStageChange($deal, $from, $to, $now, $this->userHelper->getUser(), $this->campaignName);
        $this->em->persist($change);

        return $change;
    }

    /**
     * Campaigns can answer each other's moves, so they make the same move of a deal only once until a person moves it.
     *
     * @return bool false when a campaign has already made this move and the deal stayed where it is
     */
    public function moveByCampaign(Deal $deal, Stage $stage, string $campaignName): bool
    {
        $from = $deal->getStage();
        if ($from?->getId() === $stage->getId()) {
            return true;
        }

        if (null !== $from && $this->stageChangeRepository->hasCampaignMoved((int) $deal->getId(), (int) $from->getId(), (int) $stage->getId())) {
            return false;
        }

        $deal->setStage($stage);
        $this->saveByCampaign($deal, $campaignName);

        return true;
    }

    /**
     * Save a deal that a campaign has created or changed.
     */
    public function saveByCampaign(Deal $deal, string $campaignName): void
    {
        $this->campaignName = $campaignName;
        try {
            $this->saveEntity($deal);
        } finally {
            $this->campaignName = null;
        }
    }

    /**
     * The first person on a deal becomes its primary contact.
     */
    public function addPerson(Deal $deal, Lead $contact, ?string $role): void
    {
        $isFirst = [] === $deal->getPeople();
        $deal->addPerson($contact, $role);
        if ($isFirst) {
            $deal->setContact($contact);
        }

        $this->saveEntity($deal);
    }

    public function updatePerson(Deal $deal, DealContact $person, ?string $role, bool $makePrimary): void
    {
        $deal->changeRole($person, $role);
        if ($makePrimary) {
            $deal->setContact($person->getContact());
        }

        $this->saveEntity($deal);
    }

    /**
     * @return bool false when the person is the primary contact, others remain and none of them was chosen instead
     */
    public function removePerson(Deal $deal, DealContact $person, ?DealContact $newPrimary = null): bool
    {
        if ($person->isPrimary()) {
            if (\count($deal->getPeople()) > 1 && (null === $newPrimary || $newPrimary === $person)) {
                return false;
            }

            $deal->setContact($newPrimary === $person ? null : $newPrimary?->getContact());
        }

        $this->takeOffDeal($deal, $person);
        $this->saveEntity($deal);

        return true;
    }

    private function takeOffDeal(Deal $deal, DealContact $person): void
    {
        $deal->removePerson($person);
        $this->em->remove($person);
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
