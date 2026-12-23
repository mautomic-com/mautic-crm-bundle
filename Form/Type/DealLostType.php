<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use MauticPlugin\MautomicCrmBundle\Entity\LostReason;
use MauticPlugin\MautomicCrmBundle\Entity\LostReasonRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * The question asked when a deal is moved to a lost stage.
 *
 * @extends AbstractType<array{lostReason: ?LostReason, lostComment: ?string}>
 */
class DealLostType extends AbstractType
{
    public function __construct(
        private LostReasonRepository $lostReasonRepository,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isRequired = $this->lostReasonRepository->hasChoices();

        // The browser's own list: Mautic's searchable one is cut off by the edge of the dialog.
        $builder->add('lostReason', LostReasonChoiceType::class, [
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control not-chosen'],
            'required'    => $isRequired,
            'constraints' => $isRequired ? [new NotNull(['message' => 'mautomic_crm.deal.lost_reason.required'])] : [],
        ]);

        $builder->add('lostComment', TextareaType::class, [
            'label'       => 'mautomic_crm.deal.lost_comment',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control', 'rows' => 2],
            'required'    => false,
            'constraints' => [new Length(['max' => 5000])],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'deal_lost';
    }
}
