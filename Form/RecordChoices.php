<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;

/**
 * The contacts, companies and deals a person can choose in forms: all they may see.
 *
 * A form offers the first ones, and typing in the field finds the others.
 */
final class RecordChoices
{
    public const LIMIT = 200;

    private const FOUND = 20;

    private const SEARCHED = [
        Lead::class    => ['r.firstname', 'r.lastname', "CONCAT(COALESCE(r.firstname, ''), ' ', COALESCE(r.lastname, ''))", 'r.email', 'r.company'],
        Company::class => ['r.name'],
        Deal::class    => ['r.name'],
    ];

    private const ORDER = [
        Lead::class    => ['r.lastname', 'r.firstname', 'r.id'],
        Company::class => ['r.name', 'r.id'],
        Deal::class    => ['r.name', 'r.id'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CorePermissions $security,
        private readonly UserHelper $userHelper,
        private readonly RecordVisibility $visibility,
    ) {
    }

    /**
     * @param class-string $class
     * @param int          $selectedId the record that is already chosen: it stays, whoever may see it
     * @param int[]        $excluded
     */
    public function createQuery(string $class, int $selectedId = 0, array $excluded = []): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->select('r')->from($class, 'r');

        $conditions = [];
        if (Deal::class === $class) {
            $canView = $this->visibility->canView('deals');
            $onlyOf  = $this->visibility->onlyOf('deals');
        } else {
            // Mautic guards companies with the permissions for contacts, too
            $canView = (bool) $this->security->isGranted(['lead:leads:viewown', 'lead:leads:viewother'], 'MATCH_ONE');
            $onlyOf  = $this->security->isGranted('lead:leads:viewother') ? null : (int) $this->userHelper->getUser()?->getId();
        }
        if (!$canView) {
            $conditions[] = '1 = 0';
        } elseif (null !== $onlyOf) {
            $conditions[] = 'COALESCE(IDENTITY(r.owner), r.createdBy) = :recordsOf';
            $qb->setParameter('recordsOf', $onlyOf);
        }
        if ([] !== $conditions) {
            $qb->where('('.implode(' AND ', $conditions).') OR r.id = :selectedRecord')->setParameter('selectedRecord', $selectedId);
        }

        if ([] !== $excluded) {
            $qb->andWhere('r.id NOT IN (:excluded)')->setParameter('excluded', $excluded);
        }

        return $qb;
    }

    /**
     * The first ones, for the list that opens before anybody types.
     *
     * @param class-string $class
     */
    public function limit(QueryBuilder $query, string $class, int $selectedId = 0, int $limit = self::LIMIT): QueryBuilder
    {
        $qb = clone $query;
        // Visitors whom nobody knows yet have only a number
        $known = match ($class) {
            Lead::class => "r.firstname <> '' OR r.lastname <> '' OR r.email <> '' OR r.company <> ''",
            Deal::class => 'r.isPublished = true',
            default     => "r.name <> ''",
        };
        $qb->andWhere("({$known}) OR r.id = :selectedFirst")
            ->setParameter('selectedFirst', $selectedId)
            ->addSelect('CASE WHEN r.id = :selectedFirst THEN 0 ELSE 1 END AS HIDDEN selectedOrder')
            ->orderBy('selectedOrder', 'ASC')
            ->setMaxResults($limit);
        foreach (self::ORDER[$class] as $field) {
            $qb->addOrderBy($field, 'ASC');
        }

        return $qb;
    }

    /**
     * @param class-string $class
     *
     * @return list<array{value: int, text: string}>
     */
    public function find(string $class, string $text): array
    {
        $query = $this->createQuery($class);
        $words = preg_split('/\s+/', trim($text), 5, PREG_SPLIT_NO_EMPTY) ?: [];
        if ([] === $words) {
            return [];
        }
        foreach ($words as $i => $word) {
            $query->andWhere(implode(' OR ', array_map(static fn (string $field): string => "{$field} LIKE :word{$i}", self::SEARCHED[$class])))
                ->setParameter('word'.$i, '%'.addcslashes($word, '%_\\').'%');
        }

        $found = [];
        foreach ($this->limit($query, $class, limit: self::FOUND)->getQuery()->getResult() as $record) {
            $label   = self::getLabel($record);
            $email   = $record instanceof Lead ? (string) $record->getEmail() : '';
            $found[] = ['value' => (int) $record->getId(), 'text' => '' === $email || $email === $label ? $label : "{$label} ({$email})"];
        }

        return $found;
    }

    public static function getLabel(object $record): string
    {
        return match (true) {
            $record instanceof Lead                                => trim($record->getName()) ?: $record->getEmail() ?: 'Contact #'.$record->getId(),
            $record instanceof Company || $record instanceof Deal => (string) $record->getName(),
            default                                               => throw new \InvalidArgumentException($record::class),
        };
    }
}
