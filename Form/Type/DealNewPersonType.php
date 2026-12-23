<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * "Add new" on the deal page: a person known only by email.
 * PersonLookup checks the address, because the answer also depends on the deal and on the user.
 *
 * @extends AbstractType<array{email: string, firstname: ?string, lastname: ?string, role: string}>
 */
class DealNewPersonType extends AbstractType
{
    /** The length of these columns in Mautic's contact table. */
    private const MAX_LENGTH = 191;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('email', EmailType::class, [
            'label'       => 'mautic.core.type.email',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control', 'autocomplete' => 'off', 'maxlength' => self::MAX_LENGTH],
            'constraints' => [
                new NotBlank(['message' => 'mautomic_crm.deal.person.email.invalid']),
                new Length(['max' => self::MAX_LENGTH]),
            ],
        ]);

        foreach (['firstname', 'lastname'] as $name) {
            $builder->add($name, TextType::class, [
                'label'       => 'mautic.core.'.$name,
                'label_attr'  => ['class' => 'control-label'],
                'attr'        => ['class' => 'form-control', 'autocomplete' => 'off', 'maxlength' => self::MAX_LENGTH],
                'required'    => false,
                'constraints' => [new Length(['max' => self::MAX_LENGTH])],
            ]);
        }

        $builder->add('role', PersonRoleType::class);
    }

    public function getBlockPrefix(): string
    {
        return 'deal_new_person';
    }
}
