<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Helper\BuilderChoices;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * The stages are listed as "Pipeline > Stage", so choosing a stage also chooses the pipeline.
 */
class MoveDealActionType extends AbstractType
{
    public function __construct(
        private readonly StageRepository $stageRepository,
        private readonly BuilderChoices $builderChoices,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('to_stage', ChoiceType::class, [
            'label'                     => 'mautomic_crm.campaign.move_to',
            'label_attr'                => ['class' => 'control-label required'],
            'attr'                      => ['class' => 'form-control', 'tooltip' => 'mautomic_crm.campaign.move_to.tooltip'],
            'required'                  => false,
            'placeholder'               => 'mautomic_crm.campaign.to_stage.placeholder',
            'constraints'               => [new NotBlank(['message' => 'mautomic_crm.campaign.to_stage.required'])],
            'choices'                   => $this->builderChoices->getChoices($this->stageRepository),
            'choice_translation_domain' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'move_deal_action';
    }
}
