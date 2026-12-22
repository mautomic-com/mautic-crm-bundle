<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<Pipeline>
 */
class PipelineRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'p';
    }

    /**
     * @return array<array<string>>
     */
    protected function getDefaultOrder(): array
    {
        return [
            [$this->getTableAlias().'.name', 'ASC'],
        ];
    }

    /**
     * @param \Doctrine\ORM\QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $q
     *
     * @return array{string, array<mixed>}
     */
    protected function addCatchAllWhereClause($q, $filter): array
    {
        return $this->addStandardCatchAllWhereClause($q, $filter, ['p.name', 'p.description']);
    }

    /**
     * @param \Doctrine\ORM\QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $q
     *
     * @return array{string, array<mixed>}
     */
    protected function addSearchCommandWhereClause($q, $filter): array
    {
        return $this->addStandardSearchCommandWhereClause($q, $filter);
    }

    /**
     * @return string[]
     */
    public function getSearchCommands(): array
    {
        return $this->getStandardSearchCommands();
    }

    public function getDefaultPipeline(): ?Pipeline
    {
        return $this->findOneBy(['isDefault' => true]);
    }

    /**
     * Published (or only unpublished) pipelines, as name => id.
     *
     * @return array<string, int>
     */
    public function getChoices(bool $isPublished = true): array
    {
        /** @var array<array{id: int, name: string}> $rows */
        $rows = $this->createQueryBuilder('p')
            ->select('p.id, p.name')
            ->where('p.isPublished = :published')
            ->setParameter('published', $isPublished)
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $choices = [];
        foreach ($rows as $row) {
            $label = $row['name'];
            if (isset($choices[$label])) {
                $label .= ' ('.$row['id'].')';
            }
            $choices[$label] = $row['id'];
        }

        return $choices;
    }
}
