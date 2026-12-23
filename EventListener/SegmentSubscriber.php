<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\LeadBundle\Event\LeadListFiltersChoicesEvent;
use Mautic\LeadBundle\Event\SegmentDictionaryGenerationEvent;
use Mautic\LeadBundle\LeadEvents;
use Mautic\LeadBundle\Provider\TypeOperatorProviderInterface;
use Mautic\LeadBundle\Segment\OperatorOptions;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Helper\BuilderChoices;
use MauticPlugin\MautomicCrmBundle\Segment\DealFilterQueryBuilder;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class SegmentSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private TypeOperatorProviderInterface $typeOperatorProvider,
        private TranslatorInterface $translator,
        private PipelineRepository $pipelineRepository,
        private StageRepository $stageRepository,
        private BuilderChoices $builderChoices,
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
            'properties' => ['type' => 'select', 'list' => $this->builderChoices->getChoices($this->pipelineRepository)],
            'operators'  => $listOperators,
            'object'     => 'lead',
        ]);

        $event->addChoice('lead', 'deal_stage', [
            'label'      => $this->translator->trans('mautomic_crm.segment.filter.deal_stage'),
            'properties' => ['type' => 'select', 'list' => $this->builderChoices->getChoices($this->stageRepository)],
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
            'type'                => DealFilterQueryBuilder::getServiceId(),
            'foreign_table'       => 'mautomic_deals',
            'foreign_table_field' => 'contact_id',
            'table'               => 'leads',
            'table_field'         => 'id',
            'field'               => 'pipeline_id',
        ]);

        $event->addTranslation('deal_stage', [
            'type'                => DealFilterQueryBuilder::getServiceId(),
            'foreign_table'       => 'mautomic_deals',
            'foreign_table_field' => 'contact_id',
            'table'               => 'leads',
            'table_field'         => 'id',
            'field'               => 'stage_id',
        ]);

        $event->addTranslation('deal_amount', [
            'type'                => DealFilterQueryBuilder::getServiceId(),
            'foreign_table'       => 'mautomic_deals',
            'foreign_table_field' => 'contact_id',
            'table'               => 'leads',
            'table_field'         => 'id',
            'field'               => 'amount',
        ]);
    }
}
