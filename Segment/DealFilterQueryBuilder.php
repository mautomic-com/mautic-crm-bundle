<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Segment;

use Mautic\LeadBundle\Segment\ContactSegmentFilter;
use Mautic\LeadBundle\Segment\Query\Filter\BaseFilterQueryBuilder;
use Mautic\LeadBundle\Segment\Query\QueryBuilder;

/**
 * Filters contacts by a column of the deals they are on.
 *
 * Same rules as Mautic's ForeignValueFilterQueryBuilder, which can only follow a contact column in the filtered
 * table itself. Here the contact is linked through the people on the deal.
 */
class DealFilterQueryBuilder extends BaseFilterQueryBuilder
{
    /**
     * These match a contact when none of their deals has the value.
     */
    private const NEGATIVE_OPERATORS = ['empty', 'neq', 'notIn', 'notLike'];

    public static function getServiceId(): string
    {
        return self::class;
    }

    public function applyQuery(QueryBuilder $queryBuilder, ContactSegmentFilter $filter): QueryBuilder
    {
        $operator = $filter->getOperator();
        $values   = $filter->getParameterValue();
        $names    = \is_array($values)
            ? array_map(fn (): string => $this->generateRandomParameterName(), array_values($values))
            : $this->generateRandomParameterName();
        $holder   = $filter->getParameterHolder($names);
        $contact  = $queryBuilder->getTableAlias(MAUTIC_TABLE_PREFIX.'leads');
        $deal     = $this->generateRandomParameterName();
        $person   = $this->generateRandomParameterName();
        $column   = $deal.'.'.$filter->getField();

        $deals = $queryBuilder->createQueryBuilder();
        $expr  = $deals->expr();
        $deals->select('NULL')
            ->from(MAUTIC_TABLE_PREFIX.'mautomic_deal_contacts', $person)
            ->innerJoin($person, $filter->getTable(), $deal, "{$deal}.id = {$person}.deal_id")
            ->where("{$person}.contact_id = {$contact}.id")
            ->andWhere("{$deal}.is_published = 1");

        $condition = match ($operator) {
            'empty', 'notEmpty' => null,
            'neq'               => $expr->or($expr->eq($column, $holder), $expr->isNull($column)),
            'notIn'             => $expr->in($column, $holder),
            'notLike'           => $expr->or($expr->isNull($column), $expr->like($column, $holder)),
            'regexp'            => "{$column} REGEXP {$holder}",
            'notRegexp'         => "{$column} NOT REGEXP {$holder}",
            default             => $expr->{$operator}($column, $holder),
        };
        if (null !== $condition) {
            $deals->andWhere($condition);
        }

        $queryBuilder->addLogic(
            \in_array($operator, self::NEGATIVE_OPERATORS, true)
                ? $queryBuilder->expr()->notExists($deals->getSQL())
                : $queryBuilder->expr()->exists($deals->getSQL()),
            $filter->getGlue()
        );
        $queryBuilder->setParametersPairs($names, $values);

        return $queryBuilder;
    }
}
