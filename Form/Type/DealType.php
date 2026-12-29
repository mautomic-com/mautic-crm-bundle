<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CategoryBundle\Form\Type\CategoryListType;
use Mautic\CoreBundle\Form\DataTransformer\IdToEntityModelTransformer;
use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\EventListener\FormExitSubscriber;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Form\Type\UserListType;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValueRepository;
use MauticPlugin\MautomicCrmBundle\Entity\LostReasonRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Form\CustomFieldValues;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<Deal>
 */
class DealType extends AbstractType
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DealFieldRepository $dealFieldRepository,
        private DealFieldValueRepository $dealFieldValueRepository,
        private LostReasonRepository $lostReasonRepository,
        private TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventSubscriber(new CleanFormSubscriber([]));
        $builder->addEventSubscriber(new FormExitSubscriber('mautomic_crm.deal', $options));

        $builder->add('name', TextType::class, [
            'label'      => 'mautomic_crm.deal.name',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
        ]);

        $builder->add('description', TextareaType::class, [
            'label'      => 'mautic.core.description',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'required'   => false,
        ]);

        $builder->add('amount', MoneyType::class, [
            'label'      => 'mautomic_crm.deal.amount',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'required'   => false,
            'currency'   => false,
        ]);

        $currentCurrency = ($options['data'] ?? null) instanceof Deal ? $options['data']->getCurrency() : null;
        $builder->add('currency', TextType::class, [
            'label'      => 'mautomic_crm.deal.currency',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control', 'maxlength' => 3, 'placeholder' => 'EUR'],
            'required'   => false,
            // Whatever a deal already has stays, so that it can still be edited
            'constraints' => new Callback(static function (?string $currency, ExecutionContextInterface $context) use ($currentCurrency): void {
                if (null !== $currency && 1 !== preg_match('/^[a-z]{3}$/i', $currency) && $currency !== $currentCurrency) {
                    $context->addViolation('mautomic_crm.deal.currency.invalid');
                }
            }),
        ]);

        $builder->add('source', TextType::class, [
            'label'      => 'mautomic_crm.deal.source',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => [
                'class'       => 'form-control',
                'maxlength'   => 191,
                'list'        => 'deal-sources',
                'placeholder' => null === ($options['data'] ?? null)?->getId() ? 'mautomic_crm.deal.source.auto' : 'mautomic_crm.deal.source.unknown',
            ],
            'required'   => false,
        ]);

        $builder->add('closeDate', DateType::class, [
            'label'      => 'mautomic_crm.deal.close_date',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'widget'     => 'single_text',
            'required'   => false,
        ]);

        $builder->add('pipeline', EntityType::class, [
            'class'        => Pipeline::class,
            'choice_label' => 'name',
            'label'        => 'mautomic_crm.deal.pipeline',
            'label_attr'   => ['class' => 'control-label'],
            'attr'          => ['class' => 'form-control'],
            'required'      => true,
            'query_builder' => fn (PipelineRepository $repo) => $repo->createQueryBuilder('p')
                ->where('p.isPublished = :published OR p.id = :current')
                ->setParameter('published', true)
                ->setParameter('current', ($options['data'] ?? null) instanceof Deal ? (int) $options['data']->getPipeline()?->getId() : 0)
                ->orderBy('p.name', 'ASC'),
        ]);

        $builder->add('stage', EntityType::class, [
            'class'         => Stage::class,
            'choice_label'  => 'name',
            'label'         => 'mautomic_crm.deal.stage',
            'label_attr'    => ['class' => 'control-label'],
            'attr'          => ['class' => 'form-control'],
            'group_by'      => static fn (Stage $stage): string => (string) $stage->getPipeline()?->getName(),
            'choice_attr'   => static fn (Stage $stage): array => ['data-type' => $stage->getType(), 'data-pipeline' => $stage->getPipeline()?->getId()],
            'required'      => true,
            'query_builder' => fn (StageRepository $repo) => $repo->createQueryBuilder('s')
                ->addSelect('p')
                ->join('s.pipeline', 'p')
                ->orderBy('p.name', 'ASC')
                ->addOrderBy('s.order', 'ASC'),
        ]);

        $this->addLostFields($builder, $options);

        $builder->add('contact', RecordType::class, [
            'class'    => Lead::class,
            'label'    => 'mautomic_crm.deal.contact',
            'required' => false,
            'selected' => ($options['data'] ?? null) instanceof Deal ? $options['data']->getContact() : null,
        ]);

        $builder->add('company', RecordType::class, [
            'class'    => Company::class,
            'label'    => 'mautomic_crm.deal.company',
            'required' => false,
            'selected' => ($options['data'] ?? null) instanceof Deal ? $options['data']->getCompany() : null,
        ]);

        $builder->add(
            $builder->create(
                'owner',
                UserListType::class,
                [
                    'label'      => 'mautomic_crm.deal.owner',
                    'label_attr' => ['class' => 'control-label'],
                    'attr'       => ['class' => 'form-control'],
                    'required'   => false,
                    'multiple'   => false,
                ]
            )
            ->addModelTransformer(new IdToEntityModelTransformer($this->entityManager, User::class))
        );

        $builder->add('category', CategoryListType::class, [
            'bundle' => 'plugin:mautomicCrm',
        ]);

        $builder->add('isPublished', YesNoButtonGroupType::class);

        $this->addCustomFields($builder, $options);

        if (!empty($options['action'])) {
            $builder->setAction($options['action']);
        }

        $builder->add('buttons', FormButtonsType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'          => Deal::class,
            // Values by alias, or null for those of the deal
            'custom_field_values' => null,
            // The API may set a deal to lost without a reason
            'ask_lost_reason'     => false,
        ]);
        $resolver->setAllowedTypes('ask_lost_reason', 'bool');
    }

    /**
     * @param array<string, mixed> $options
     */
    private function addLostFields(FormBuilderInterface $builder, array $options): void
    {
        $deal = ($options['data'] ?? null) instanceof Deal ? $options['data'] : new Deal();

        $builder->add('lostReason', LostReasonChoiceType::class, [
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'required'   => false,
            'current'    => $deal->getLostReason(),
        ]);

        $builder->add('lostComment', TextareaType::class, [
            'label'      => 'mautomic_crm.deal.lost_comment',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control', 'rows' => 2],
            'required'   => false,
        ]);

        // A deal lost without a reason, before reasons existed or through the API, can still be edited as it is.
        $hasNoReason = null !== $deal->getId() && 'lost' === $deal->getStage()?->getType() && null === $deal->getLostReason();
        if (!$options['ask_lost_reason'] || $hasNoReason || !$this->lostReasonRepository->hasChoices()) {
            return;
        }

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $deal = $event->getData();
            if ($deal instanceof Deal && 'lost' === $deal->getStage()?->getType() && null === $deal->getLostReason()) {
                $event->getForm()->get('lostReason')->addError(new FormError(
                    $this->translator->trans('mautomic_crm.deal.lost_reason.required', [], 'validators')
                ));
            }
        });
    }

    /**
     * @param array<string, mixed> $options
     */
    private function addCustomFields(FormBuilderInterface $builder, array $options): void
    {
        $publishedFields   = $this->dealFieldRepository->getPublishedFields();
        $dealId            = ($options['data'] ?? null) instanceof Deal ? (int) $options['data']->getId() : 0;
        $customFieldValues = $options['custom_field_values'] ?? ($dealId > 0 ? $this->dealFieldValueRepository->getValuesForDeal($dealId) : []);

        foreach ($publishedFields as $field) {
            $value = (string) ($customFieldValues[$field->getAlias()] ?? '');
            $fits  = '' !== $value && CustomFieldValues::fits($field, $value);

            ['type' => $type, 'options' => $fieldOptions] = $this->getFieldFormOptions($field, $fits ? $value : null);
            if ($field->getIsRequired()) {
                $fieldOptions['constraints'] = [new NotBlank(['message' => 'boolean' === $field->getType() ? 'mautomic_crm.deal_field.answer.required' : 'mautomic_crm.deal_field.value.required'])];
            }
            if ($fits) {
                $fieldOptions['data'] = CustomFieldValues::toForm($field, $value);
            } elseif ('' !== $value) {
                $fieldOptions['help']                        = 'mautomic_crm.deal_field.value.kept';
                $fieldOptions['help_translation_parameters'] = ['%value%' => mb_strimwidth($value, 0, 100, '…')];
            }

            $child = $builder->create(CustomFieldValues::PREFIX.$field->getAlias(), $type, $fieldOptions);
            if ('' !== $value && !$fits) {
                $child->setAttribute(CustomFieldValues::KEPT, $value);
            }
            $builder->add($child);
        }
    }

    /**
     * @param string|null $value what the deal has now
     *
     * @return array{type: class-string, options: array<string, mixed>}
     */
    private function getFieldFormOptions(DealField $field, ?string $value): array
    {
        $baseOptions = [
            'label'      => $field->getLabel(),
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'required'   => $field->getIsRequired(),
            'mapped'     => false,
        ];

        return match ($field->getType()) {
            'textarea' => [
                'type'    => TextareaType::class,
                'options' => $baseOptions,
            ],
            'number' => [
                'type'    => NumberType::class,
                'options' => $baseOptions,
            ],
            'select' => [
                'type'    => ChoiceType::class,
                'options' => array_merge($baseOptions, [
                    'choices'     => $this->getSelectChoices($field, $value),
                    'placeholder' => '',
                ]),
            ],
            'date' => [
                'type'    => DateType::class,
                'options' => array_merge($baseOptions, [
                    'widget' => 'single_text',
                    'input'  => 'string',
                ]),
            ],
            'boolean' => [
                'type'    => YesNoButtonGroupType::class,
                'options' => [
                    'label'    => $field->getLabel(),
                    'required' => $field->getIsRequired(),
                    'mapped'   => false,
                ],
            ],
            default => [
                'type'    => TextType::class,
                'options' => $baseOptions,
            ],
        };
    }

    /**
     * A value that was taken off the list stays on this deal until somebody chooses another one.
     *
     * @return array<string, string>
     */
    private function getSelectChoices(DealField $field, ?string $value): array
    {
        $options = $field->getSelectOptions();
        $choices = array_combine($options, $options);
        if (null !== $value && !\in_array($value, $options, true)) {
            $choices[$this->translator->trans('mautomic_crm.deal_field.old_option', ['%value%' => $value])] = $value;
        }

        return $choices;
    }
}
