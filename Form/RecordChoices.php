<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;

/**
 * The contacts and companies offered in a form's dropdown.
 *
 * The lists are limited, so the record already set on the entity comes first: otherwise it could be missing
 * from the list, and saving the form would clear it.
 */
final class RecordChoices
{
    public const LIMIT = 200;

    /**
     * @return \Closure(EntityRepository<Lead>): QueryBuilder
     */
    public static function contacts(?Lead $selected): \Closure
    {
        return self::queryBuilder((int) $selected?->getId(), ['lastname', 'firstname']);
    }

    /**
     * @return \Closure(EntityRepository<Company>): QueryBuilder
     */
    public static function companies(?Company $selected): \Closure
    {
        return self::queryBuilder((int) $selected?->getId(), ['name']);
    }

    /**
     * @param string[] $orderBy
     */
    private static function queryBuilder(int $selectedId, array $orderBy): \Closure
    {
        return static function (EntityRepository $repository) use ($selectedId, $orderBy): QueryBuilder {
            $qb = $repository->createQueryBuilder('r')->setMaxResults(self::LIMIT);

            if ($selectedId > 0) {
                $qb->addSelect('CASE WHEN r.id = :selectedRecord THEN 0 ELSE 1 END AS HIDDEN selectedFirst')
                    ->setParameter('selectedRecord', $selectedId)
                    ->addOrderBy('selectedFirst', 'ASC');
            }

            foreach ($orderBy as $field) {
                $qb->addOrderBy('r.'.$field, 'ASC');
            }

            return $qb;
        };
    }
}
