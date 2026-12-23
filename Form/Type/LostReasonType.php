<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\EventListener\FormExitSubscriber;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use MauticPlugin\MautomicCrmBundle\Entity\LostReason;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A reason in the CRM settings.
 *
 * @extends AbstractType<LostReason>
 */
class LostReasonType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventSubscriber(new CleanFormSubscriber([]));
        $builder->addEventSubscriber(new FormExitSubscriber('mautomic_crm.lost_reason', $options));

        $builder->add('name', TextType::class, [
            'label'      => 'mautomic_crm.lost_reason.name',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
        ]);

        $builder->add('order', IntegerType::class, [
            'label'      => 'mautomic_crm.lost_reason.order',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control', 'tooltip' => 'mautomic_crm.lost_reason.order.tooltip'],
            'required'   => false,
        ]);

        $builder->add('isPublished', YesNoButtonGroupType::class);

        if (!empty($options['action'])) {
            $builder->setAction($options['action']);
        }

        $builder->add('buttons', FormButtonsType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LostReason::class,
        ]);
    }
}
