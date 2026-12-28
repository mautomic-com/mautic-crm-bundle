<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Who handles a conversation, and which deal it is about.
 *
 * @extends AbstractType<MailThread>
 */
class MailThreadType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('owner', ChoiceType::class, [
            'label'        => 'mautomic_crm.inbox.owner',
            'label_attr'   => ['class' => 'control-label'],
            'attr'         => ['class' => 'form-control'],
            'choices'      => $options['people'],
            'choice_label' => 'name',
            'choice_value' => 'id',
            'placeholder'  => 'mautomic_crm.inbox.nobody',
            'required'     => false,
        ]);

        $thread = $options['data'] ?? null;
        $builder->add('deal', RecordType::class, [
            'class'       => Deal::class,
            'label'       => 'mautomic_crm.inbox.deal',
            'placeholder' => 'mautomic_crm.inbox.deal.choose',
            'required'    => false,
            'selected'    => $thread instanceof MailThread ? $thread->getDeal() : null,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => MailThread::class, 'people' => []]);
        $resolver->setAllowedTypes('people', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'mail_thread';
    }
}
