<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * The role of a person on a deal.
 *
 * @extends AbstractType<string>
 */
class PersonRoleType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label'       => 'mautomic_crm.deal.person.role',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control'],
            'placeholder' => 'mautomic_crm.deal.person.role.choose',
            'constraints' => [new NotBlank(['message' => 'mautomic_crm.deal.person.role.required'])],
            'choices'     => array_combine(
                array_map(static fn (string $role): string => 'mautomic_crm.deal.person.role.'.$role, DealContact::ROLES),
                DealContact::ROLES
            ),
        ]);
    }

    public function getParent(): string
    {
        return ChoiceType::class;
    }
}
