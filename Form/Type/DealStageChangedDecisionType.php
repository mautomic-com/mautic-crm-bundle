<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Helper\BuilderChoices;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * The stages are listed as "Pipeline > Stage", so choosing a stage also chooses the pipeline.
 */
class DealStageChangedDecisionType extends AbstractType
{
    public function __construct(
        private readonly StageRepository $stageRepository,
        private readonly BuilderChoices $builderChoices,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $stages = $this->builderChoices->getChoices($this->stageRepository);

        $builder->add('to_stage', ChoiceType::class, [
            'label'                     => 'mautomic_crm.campaign.to_stage',
            'label_attr'                => ['class' => 'control-label required'],
            'attr'                      => ['class' => 'form-control'],
            'required'                  => false,
            'placeholder'               => 'mautomic_crm.campaign.to_stage.placeholder',
            'constraints'               => [new NotBlank(['message' => 'mautomic_crm.campaign.to_stage.required'])],
            'choices'                   => $stages,
            'choice_translation_domain' => false,
        ]);

        $builder->add('from_stage', ChoiceType::class, [
            'label'                     => 'mautomic_crm.campaign.from_stage',
            'label_attr'                => ['class' => 'control-label'],
            'attr'                      => ['class' => 'form-control'],
            'required'                  => false,
            'placeholder'               => 'mautomic_crm.campaign.from_stage.any',
            'choices'                   => $stages,
            'choice_translation_domain' => false,
        ]);

        $builder->add('all_people', YesNoButtonGroupType::class, [
            'label' => 'mautomic_crm.campaign.all_people',
            'attr'  => ['tooltip' => 'mautomic_crm.campaign.all_people.tooltip'],
            'data'  => (bool) ($options['data']['all_people'] ?? false),
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'deal_stage_changed_decision';
    }
}
