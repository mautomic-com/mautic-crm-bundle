<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * "Save view" above the deal list. The filters to save are in the address the form is sent to.
 *
 * @extends AbstractType<array{name: ?string, shared: bool}>
 */
class DealViewType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label'       => 'mautomic_crm.deal.view.name',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control', 'maxlength' => 100],
            'constraints' => [new NotBlank(), new Length(['max' => 100])],
        ]);

        $builder->add('shared', CheckboxType::class, [
            'label'    => 'mautomic_crm.deal.view.shared',
            'required' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'deal_view';
    }
}
