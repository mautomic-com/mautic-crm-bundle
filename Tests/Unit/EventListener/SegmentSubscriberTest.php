<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\EventListener;

use Mautic\LeadBundle\Event\LeadListFiltersChoicesEvent;
use Mautic\LeadBundle\Event\SegmentDictionaryGenerationEvent;
use Mautic\LeadBundle\Provider\TypeOperatorProviderInterface;
use MauticPlugin\MautomicCrmBundle\EventListener\SegmentSubscriber;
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

        $this->translator = $this->createMock(TranslatorInterface::class);
        $this->translator->method('trans')->willReturnArgument(0);

        $this->subscriber = new SegmentSubscriber(
            $this->typeOperatorProvider,
            $this->translator,
        );
    }

    public function testOnGenerateSegmentFiltersRegistersThreeFilters(): void
    {
        $event = $this->createFiltersEvent('mautic_segment_action');

        $this->subscriber->onGenerateSegmentFilters($event);

        $choices = $event->getChoices();
        $this->assertSame(['lead'], array_keys($choices));
        $this->assertEqualsCanonicalizing(['deal_pipeline', 'deal_stage', 'deal_amount'], array_keys($choices['lead']));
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
