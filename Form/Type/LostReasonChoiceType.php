<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use MauticPlugin\MautomicCrmBundle\Entity\LostReason;
use MauticPlugin\MautomicCrmBundle\Entity\LostReasonRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Chooses why a deal was lost.
 *
 * @extends AbstractType<LostReason>
 */
class LostReasonChoiceType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'         => LostReason::class,
            'choice_label'  => 'name',
            'label'         => 'mautomic_crm.deal.lost_reason',
            'placeholder'   => 'mautomic_crm.deal.lost_reason.choose',
            'current'       => null,
            'query_builder' => static fn (Options $options): \Closure => static fn (LostReasonRepository $repository) => $repository->createChoicesQueryBuilder($options['current']),
        ]);
        $resolver->setAllowedTypes('current', ['null', LostReason::class]);
    }

    public function getParent(): string
    {
        return EntityType::class;
    }
}
