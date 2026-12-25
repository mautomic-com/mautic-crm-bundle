<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Helper\DealFileStorage;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * @extends AbstractType<array<string, mixed>>
 */
class SettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add(CrmSettings::FILE_TYPES, TextType::class, [
            'label'       => 'mautomic_crm.settings.file_types',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control'],
            'help'        => 'mautomic_crm.settings.file_types.help',
            'required'    => false,
            'constraints' => [
                new Count(['min' => 1, 'minMessage' => 'mautomic_crm.settings.file_types.empty']),
                new Callback(static function (array $types, ExecutionContextInterface $context): void {
                    $forbidden = array_intersect($types, DealFileStorage::FORBIDDEN_TYPES);
                    if ([] !== $forbidden) {
                        $context->addViolation('mautomic_crm.settings.file_types.forbidden', ['%types%' => implode(', ', $forbidden)]);
                    }
                }),
            ],
        ]);
        $builder->get(CrmSettings::FILE_TYPES)->addModelTransformer(new CallbackTransformer(
            static fn (?array $types): string => implode(', ', $types ?? []),
            // ".PDF, docx" and "pdf docx" are fine, too
            static fn (?string $types): array => array_values(array_unique(preg_split('/[^a-z0-9]+/', strtolower((string) $types), -1, PREG_SPLIT_NO_EMPTY) ?: []))
        ));

        $builder->add(CrmSettings::FILE_MAX_SIZE, IntegerType::class, [
            'label'                       => 'mautomic_crm.settings.file_max_size',
            'label_attr'                  => ['class' => 'control-label'],
            'attr'                        => ['class' => 'form-control', 'min' => 1],
            'help'                        => 'mautomic_crm.settings.file_max_size.help',
            'help_translation_parameters' => ['%size%' => DealFileStorage::formatSize((int) UploadedFile::getMaxFilesize())],
            'constraints'                 => [new NotBlank(), new Range(['min' => 1, 'max' => 2000])],
        ]);

        $builder->add(CrmSettings::ASSISTANT, YesNoButtonGroupType::class, [
            'label' => 'mautomic_crm.settings.assistant.on',
            'data'  => (bool) ($options['data'][CrmSettings::ASSISTANT] ?? false),
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'crm_settings';
    }
}
