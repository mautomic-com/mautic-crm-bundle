<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Form\RecordChoices;
use MauticPlugin\MautomicCrmBundle\Form\RecordLoader;
use Symfony\Bridge\Doctrine\Form\ChoiceList\DoctrineChoiceLoader;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Chooses a contact, a company or a deal. Mautic's select searches on the server while somebody types.
 */
class RecordType extends EntityType
{
    private const LOOKUPS = [
        Lead::class    => 'plugin:mautomicCrm:findContacts',
        Company::class => 'plugin:mautomicCrm:findCompanies',
        Deal::class    => 'plugin:mautomicCrm:findDeals',
    ];

    public function __construct(
        ManagerRegistry $registry,
        private readonly RecordChoices $choices,
    ) {
        parent::__construct($registry);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        parent::configureOptions($resolver);

        $resolver->setDefaults([
            // The record that was chosen before
            'selected'      => null,
            // IDs that can't be chosen
            'excluded'      => [],
            'choice_label'  => RecordChoices::getLabel(...),
            'label_attr'    => ['class' => 'control-label'],
            'attr'          => ['class' => 'form-control'],
            'placeholder'   => '',
            'query_builder' => fn (Options $options): QueryBuilder => $this->choices->createQuery($options['class'], (int) $options['selected']?->getId(), $options['excluded']),
            'choice_loader' => fn (Options $options): DoctrineChoiceLoader => new DoctrineChoiceLoader(
                $options['em'],
                $options['class'],
                $options['id_reader'],
                new RecordLoader($options['query_builder'], fn (): QueryBuilder => $this->choices->limit($options['query_builder'], $options['class'], (int) $options['selected']?->getId()))
            ),
        ]);
        $resolver->setAllowedValues('class', array_keys(self::LOOKUPS));
        $resolver->setAllowedTypes('selected', ['null', 'object']);
        $resolver->setAllowedTypes('excluded', 'int[]');
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        parent::finishView($view, $form, $options);

        $view->vars['attr'] += ['data-chosen-lookup' => self::LOOKUPS[$options['class']], 'data-model' => 'text'];
    }
}
