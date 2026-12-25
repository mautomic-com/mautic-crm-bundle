<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\EventListener\FormExitSubscriber;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<Pipeline>
 */
class PipelineType extends AbstractType
{
    public function __construct(
        private readonly StageRepository $stageRepository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventSubscriber(new CleanFormSubscriber([]));
        $builder->addEventSubscriber(new FormExitSubscriber('mautomic_crm.pipeline', $options));

        $builder->add('name', TextType::class, [
            'label'      => 'mautomic_crm.pipeline.name',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
        ]);

        $builder->add('description', TextareaType::class, [
            'label'      => 'mautic.core.description',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'required'   => false,
        ]);

        $builder->add('isDefault', YesNoButtonGroupType::class, [
            'label' => 'mautomic_crm.pipeline.is_default',
        ]);

        $builder->add('stages', CollectionType::class, [
            'entry_type'    => StageType::class,
            'allow_add'      => true,
            // Shown above the stages
            'error_bubbling' => false,
            'allow_delete'  => true,
            'by_reference'  => false,
            'prototype'     => true,
            'label'         => 'mautomic_crm.pipeline.stages',
            'entry_options' => [
                'label' => false,
            ],
        ]);

        $builder->addEventListener(FormEvents::POST_SUBMIT, $this->keepUsedStages(...));

        $builder->add('isPublished', YesNoButtonGroupType::class);

        if (!empty($options['action'])) {
            $builder->setAction($options['action']);
        }

        $builder->add('buttons', FormButtonsType::class);
    }

    /**
     * A stage with deals can't be deleted: the deals would have nowhere to be.
     */
    private function keepUsedStages(FormEvent $event): void
    {
        $pipeline = $event->getData();
        if (!$pipeline instanceof Pipeline || null === $pipeline->getId()) {
            return;
        }

        $left = array_map(static fn (Stage $stage): ?int => $stage->getId(), $pipeline->getStages()->toArray());
        foreach (array_diff_key($this->stageRepository->findUsed((int) $pipeline->getId()), array_flip(array_filter($left))) as $stage) {
            $event->getForm()->get('stages')->addError(new FormError(
                $this->translator->trans('mautomic_crm.pipeline.stage_has_deals', ['%name%' => $stage['name'], '%count%' => $stage['deals']], 'validators')
            ));
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Pipeline::class,
        ]);
    }
}
