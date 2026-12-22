<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form;

use Doctrine\ORM\QueryBuilder;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;

/**
 * The contacts offered in a form's contact dropdown.
 */
final class ContactChoices
{
    public const LIMIT = 200;

    /**
     * The list is limited, so the contact already set on the entity comes first: otherwise it could be missing
     * from the list, and saving the form would clear it.
     *
     * @return \Closure(LeadRepository): QueryBuilder
     */
    public static function queryBuilder(?Lead $selected): \Closure
    {
        $selectedId = (int) $selected?->getId();

        return static function (LeadRepository $repository) use ($selectedId): QueryBuilder {
            $qb = $repository->createQueryBuilder('l');

            if ($selectedId > 0) {
                $qb->addSelect('CASE WHEN l.id = :selectedContact THEN 0 ELSE 1 END AS HIDDEN selectedFirst')
                    ->setParameter('selectedContact', $selectedId)
                    ->addOrderBy('selectedFirst', 'ASC');
            }

            return $qb->addOrderBy('l.lastname', 'ASC')
                ->addOrderBy('l.firstname', 'ASC')
                ->setMaxResults(self::LIMIT);
        };
    }
}
