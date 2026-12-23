<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Pipelines or stages for a select in Mautic's segment and campaign builders.
 *
 * Unpublished pipelines stay at the end of the list. Without them, a saved segment or campaign that uses one would open
 * with another option selected, and saving it would silently change who it is for.
 */
final class BuilderChoices
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<string, int>
     */
    public function getChoices(PipelineRepository|StageRepository $repository): array
    {
        $choices = $repository->getChoices();
        foreach ($repository->getChoices(false) as $name => $id) {
            $choices[$this->translator->trans('mautomic_crm.segment.filter.unpublished', ['%name%' => $name])] = $id;
        }

        return $choices;
    }
}
