<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * "Add a person" on the deal page. Offers contacts who are not on the deal yet.
 *
 * @extends AbstractType<array{contact: ?Lead, role: ?string}>
 */
class DealPersonType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $deal = $options['deal'];
        \assert($deal instanceof Deal);

        $builder->add('contact', RecordType::class, [
            'class'       => Lead::class,
            'label'       => 'mautomic_crm.deal.person.contact',
            'placeholder' => 'mautomic_crm.deal.person.contact.choose',
            'constraints' => [new NotBlank()],
            'excluded'    => array_values(array_map(static fn (DealContact $person): int => (int) $person->getContact()->getId(), $deal->getPeople())),
        ]);

        $builder->add('role', PersonRoleType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('deal');
        $resolver->setAllowedTypes('deal', Deal::class);
    }

    public function getBlockPrefix(): string
    {
        return 'deal_person';
    }
}
