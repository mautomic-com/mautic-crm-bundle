<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Form\RecordChoices;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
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

        $builder->add('contact', EntityType::class, [
            'class'         => Lead::class,
            'choice_label'  => fn (Lead $lead) => $lead->getName() ?: $lead->getEmail() ?: 'Contact #'.$lead->getId(),
            'label'         => 'mautomic_crm.deal.person.contact',
            'label_attr'    => ['class' => 'control-label'],
            'attr'          => ['class' => 'form-control'],
            'placeholder'   => 'mautomic_crm.deal.person.contact.choose',
            'constraints'   => [new NotBlank()],
            'query_builder' => static function (EntityRepository $repository) use ($deal): QueryBuilder {
                $qb     = RecordChoices::contacts(null)($repository);
                $onDeal = array_map(static fn (DealContact $person): int => (int) $person->getContact()->getId(), $deal->getPeople());
                if ([] !== $onDeal) {
                    $qb->andWhere('r.id NOT IN (:onDeal)')->setParameter('onDeal', $onDeal);
                }

                return $qb;
            },
        ]);

        $builder->add('role', ChoiceType::class, [
            'label'       => 'mautomic_crm.deal.person.role',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control'],
            'placeholder' => 'mautomic_crm.deal.person.role.choose',
            'constraints' => [new NotBlank()],
            'choices'     => array_combine(
                array_map(static fn (string $role): string => 'mautomic_crm.deal.person.role.'.$role, DealContact::ROLES),
                DealContact::ROLES
            ),
        ]);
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
