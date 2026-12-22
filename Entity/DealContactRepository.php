<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<DealContact>
 */
class DealContactRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'dc';
    }

    /**
     * DQL condition: the contact is one of the people on the deal, primary or not.
     *
     * @param string $dealAlias alias of the deal in the outer query
     * @param string $parameter name of the outer query's parameter with the contact's ID
     */
    public static function isOnDeal(string $dealAlias, string $parameter): string
    {
        return sprintf(
            'EXISTS (SELECT person.id FROM %s person WHERE person.deal = %s AND person.contact = :%s)',
            DealContact::class,
            $dealAlias,
            $parameter
        );
    }
}
