<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\EventListener;

use Mautic\LeadBundle\Event\LeadListFiltersChoicesEvent;
use Mautic\LeadBundle\Event\SegmentDictionaryGenerationEvent;
use Mautic\LeadBundle\Provider\TypeOperatorProviderInterface;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\EventListener\SegmentSubscriber;
use MauticPlugin\MautomicCrmBundle\Helper\BuilderChoices;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

class SegmentSubscriberTest extends TestCase
{
    private TypeOperatorProviderInterface&MockObject $typeOperatorProvider;

    private TranslatorInterface&MockObject $translator;

    private SegmentSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->typeOperatorProvider = $this->createMock(TypeOperatorProviderInterface::class);
        $this->typeOperatorProvider->method('getOperatorsForFieldType')->willReturn([]);
        $this->typeOperatorProvider->method('getOperatorsIncluding')->willReturnArgument(0);

        $this->translator = $this->createMock(TranslatorInterface::class);
        $this->translator->method('trans')->willReturnArgument(0);

        $pipelineRepository = $this->createMock(PipelineRepository::class);
        $pipelineRepository->method('getChoices')->willReturnMap([[true, ['Sales' => 1]], [false, []]]);
        $stageRepository = $this->createMock(StageRepository::class);
        $stageRepository->method('getChoices')->willReturnMap([[true, ['Sales > Proposal' => 2]], [false, []]]);

        $this->subscriber = new SegmentSubscriber(
            $this->typeOperatorProvider,
            $this->translator,
            $pipelineRepository,
            $stageRepository,
            new BuilderChoices($this->translator),
        );
    }

    public function testOnGenerateSegmentFiltersRegistersThreeFilters(): void
    {
        $event = $this->createFiltersEvent('mautic_segment_action');

        $this->subscriber->onGenerateSegmentFilters($event);

        $choices = $event->getChoices();
        $this->assertSame(['lead'], array_keys($choices));
        $this->assertEqualsCanonicalizing(['deal_pipeline', 'deal_stage', 'deal_amount'], array_keys($choices['lead']));
        $this->assertSame(['Sales' => 1], $choices['lead']['deal_pipeline']['properties']['list']);
        $this->assertSame(['Sales > Proposal' => 2], $choices['lead']['deal_stage']['properties']['list']);
        foreach (['deal_pipeline', 'deal_stage'] as $field) {
            $this->assertSame(['=', '!=', 'empty', '!empty', 'in', '!in'], $choices['lead'][$field]['operators']);
        }
    }

    public function testOnSegmentDictionaryGenerateRegistersThreeEntries(): void
    {
        $event = new SegmentDictionaryGenerationEvent();

        $this->subscriber->onSegmentDictionaryGenerate($event);

        $translations = $event->getTranslations();
        $this->assertEqualsCanonicalizing(['deal_pipeline', 'deal_stage', 'deal_amount'], array_keys($translations));
        foreach ($translations as $attributes) {
            $this->assertSame('mautomic_deals', $attributes['foreign_table']);
            $this->assertSame('contact_id', $attributes['foreign_table_field']);
        }
    }

    public function testFiltersSkippedWhenNotSegmentation(): void
    {
        $event = $this->createFiltersEvent('mautic_dynamicContent_action');

        $this->subscriber->onGenerateSegmentFilters($event);

        $this->assertSame([], $event->getChoices());
    }

    private function createFiltersEvent(string $route): LeadListFiltersChoicesEvent
    {
        $request = new Request();
        $request->attributes->set('_route', $route);

        return new LeadListFiltersChoicesEvent([], [], $this->translator, $request);
    }
}
