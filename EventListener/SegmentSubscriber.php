<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\LeadBundle\Event\LeadListFiltersChoicesEvent;
use Mautic\LeadBundle\Event\SegmentDictionaryGenerationEvent;
use Mautic\LeadBundle\LeadEvents;
use Mautic\LeadBundle\Provider\TypeOperatorProviderInterface;
use Mautic\LeadBundle\Segment\OperatorOptions;
use Mautic\LeadBundle\Segment\Query\Filter\ForeignValueFilterQueryBuilder;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class SegmentSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private TypeOperatorProviderInterface $typeOperatorProvider,
        private TranslatorInterface $translator,
        private PipelineRepository $pipelineRepository,
        private StageRepository $stageRepository,
    ) {
    }

    /**
     * @return array<string, array<int, array<int, int|string>>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LeadEvents::LIST_FILTERS_CHOICES_ON_GENERATE => [
                ['onGenerateSegmentFilters', -10],
            ],
            LeadEvents::SEGMENT_DICTIONARY_ON_GENERATE => [
                ['onSegmentDictionaryGenerate', 0],
            ],
        ];
    }

    public function onGenerateSegmentFilters(LeadListFiltersChoicesEvent $event): void
    {
        if (!$event->isForSegmentation()) {
            return;
        }

        // No text operators: the values are IDs.
        $listOperators = $this->typeOperatorProvider->getOperatorsIncluding([
            OperatorOptions::EQUAL_TO,
            OperatorOptions::NOT_EQUAL_TO,
            OperatorOptions::EMPTY,
            OperatorOptions::NOT_EMPTY,
            OperatorOptions::INCLUDING_ANY,
            OperatorOptions::EXCLUDING_ANY,
        ]);

        $event->addChoice('lead', 'deal_pipeline', [
            'label'      => $this->translator->trans('mautomic_crm.segment.filter.deal_pipeline'),
            'properties' => ['type' => 'select', 'list' => $this->getChoices($this->pipelineRepository)],
            'operators'  => $listOperators,
            'object'     => 'lead',
        ]);

        $event->addChoice('lead', 'deal_stage', [
            'label'      => $this->translator->trans('mautomic_crm.segment.filter.deal_stage'),
            'properties' => ['type' => 'select', 'list' => $this->getChoices($this->stageRepository)],
            'operators'  => $listOperators,
            'object'     => 'lead',
        ]);

        $event->addChoice('lead', 'deal_amount', [
            'label'      => $this->translator->trans('mautomic_crm.segment.filter.deal_amount'),
            'properties' => ['type' => 'number'],
            'operators'  => $this->typeOperatorProvider->getOperatorsForFieldType('default'),
            'object'     => 'lead',
        ]);
    }

    public function onSegmentDictionaryGenerate(SegmentDictionaryGenerationEvent $event): void
    {
        $event->addTranslation('deal_pipeline', [
            'type'                => ForeignValueFilterQueryBuilder::getServiceId(),
            'foreign_table'       => 'mautomic_deals',
            'foreign_table_field' => 'contact_id',
            'table'               => 'leads',
            'table_field'         => 'id',
            'field'               => 'pipeline_id',
            'where'               => 'mautomic_deals.is_published = 1',
        ]);

        $event->addTranslation('deal_stage', [
            'type'                => ForeignValueFilterQueryBuilder::getServiceId(),
            'foreign_table'       => 'mautomic_deals',
            'foreign_table_field' => 'contact_id',
            'table'               => 'leads',
            'table_field'         => 'id',
            'field'               => 'stage_id',
            'where'               => 'mautomic_deals.is_published = 1',
        ]);

        $event->addTranslation('deal_amount', [
            'type'                => ForeignValueFilterQueryBuilder::getServiceId(),
            'foreign_table'       => 'mautomic_deals',
            'foreign_table_field' => 'contact_id',
            'table'               => 'leads',
            'table_field'         => 'id',
            'field'               => 'amount',
            'where'               => 'mautomic_deals.is_published = 1',
        ]);
    }

    /**
     * Unpublished pipelines stay at the end of the list. Without them, a saved segment that uses one
     * would open with the first option selected, and saving it would silently change who is in it.
     *
     * @return array<string, int>
     */
    private function getChoices(PipelineRepository|StageRepository $repository): array
    {
        $choices = $repository->getChoices();
        foreach ($repository->getChoices(false) as $name => $id) {
            $choices[$this->translator->trans('mautomic_crm.segment.filter.unpublished', ['%name%' => $name])] = $id;
        }

        return $choices;
    }
}
