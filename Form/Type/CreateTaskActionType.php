<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Mautic\UserBundle\Form\Type\UserListType;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Helper\BuilderChoices;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;

class CreateTaskActionType extends AbstractType
{
    public function __construct(
        private readonly PipelineRepository $pipelineRepository,
        private readonly BuilderChoices $builderChoices,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('title', TextType::class, [
            'label'       => 'mautomic_crm.task.title',
            'label_attr'  => ['class' => 'control-label required'],
            'attr'        => ['class' => 'form-control', 'placeholder' => 'mautomic_crm.campaign.task_title.placeholder'],
            'required'    => false,
            'constraints' => [new NotBlank(['message' => 'mautomic_crm.task.title.required'])],
        ]);

        $builder->add('due_days', IntegerType::class, [
            'label'       => 'mautomic_crm.campaign.due_days',
            'label_attr'  => ['class' => 'control-label required'],
            'attr'        => ['class' => 'form-control', 'min' => 0, 'tooltip' => 'mautomic_crm.campaign.due_days.tooltip'],
            'required'    => false,
            'data'        => (int) ($options['data']['due_days'] ?? 1),
            'constraints' => [
                new NotBlank(['message' => 'mautomic_crm.campaign.due_days.invalid']),
                new Range(['min' => 0, 'max' => 3650, 'notInRangeMessage' => 'mautomic_crm.campaign.due_days.invalid']),
            ],
        ]);

        $builder->add('owner', UserListType::class, [
            'label'       => 'mautomic_crm.campaign.assign_to',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control', 'tooltip' => 'mautomic_crm.campaign.assign_to.tooltip'],
            'required'    => false,
            'multiple'    => false,
            'placeholder' => 'mautomic_crm.campaign.assign_to.deal_owner',
        ]);

        $builder->add('priority', ChoiceType::class, [
            'label'       => 'mautomic_crm.task.priority',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control'],
            'placeholder' => false,
            'data'        => (string) ($options['data']['priority'] ?? 'normal'),
            'choices'     => [
                'mautomic_crm.task.priority.low'    => 'low',
                'mautomic_crm.task.priority.normal' => 'normal',
                'mautomic_crm.task.priority.high'   => 'high',
                'mautomic_crm.task.priority.urgent' => 'urgent',
            ],
        ]);

        $builder->add('pipeline', ChoiceType::class, [
            'label'                     => 'mautomic_crm.campaign.task_pipeline',
            'label_attr'                => ['class' => 'control-label'],
            'attr'                      => ['class' => 'form-control', 'tooltip' => 'mautomic_crm.campaign.task_pipeline.tooltip'],
            'required'                  => false,
            'placeholder'               => 'mautomic_crm.campaign.task_pipeline.any',
            'choices'                   => $this->builderChoices->getChoices($this->pipelineRepository),
            'choice_translation_domain' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'create_task_action';
    }
}
