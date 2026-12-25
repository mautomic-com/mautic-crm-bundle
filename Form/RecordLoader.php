<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form;

use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\ChoiceList\ORMQueryBuilderLoader;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Shows the first records of a query, and accepts all of them.
 */
#[Exclude]
final class RecordLoader extends ORMQueryBuilderLoader
{
    /** @var array<int, object> chosen in the submitted form, so that it can be shown again with an error */
    private array $chosen = [];

    /**
     * @param \Closure(): QueryBuilder $getFirst
     */
    public function __construct(
        QueryBuilder $query,
        private readonly \Closure $getFirst,
    ) {
        parent::__construct($query);
    }

    public function getEntities(): array
    {
        $records = [];
        foreach ([...($this->getFirst)()->getQuery()->getResult(), ...$this->chosen] as $record) {
            $records[spl_object_id($record)] = $record;
        }

        return array_values($records);
    }

    public function getEntitiesByIds(string $identifier, array $values): array
    {
        return $this->chosen = parent::getEntitiesByIds($identifier, $values);
    }
}
