<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<Stage>
 */
class StageRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'st';
    }

    /**
     * @return array<array<string>>
     */
    protected function getDefaultOrder(): array
    {
        return [
            [$this->getTableAlias().'.order', 'ASC'],
        ];
    }

    /**
     * Stages of the pipeline that have deals, so they can't be deleted.
     *
     * @return array<int, array{name: string, deals: int}> by ID
     */
    public function findUsed(int $pipelineId): array
    {
        /** @var array<array{id: int, name: string, deals: int|string}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('s.id, s.name, COUNT(d.id) AS deals')
            ->from(Deal::class, 'd')
            ->join('d.stage', 's')
            ->where('s.pipeline = :pipeline')
            ->setParameter('pipeline', $pipelineId)
            ->groupBy('s.id, s.name')
            ->getQuery()
            ->getArrayResult();

        $used = [];
        foreach ($rows as $row) {
            $used[$row['id']] = ['name' => $row['name'], 'deals' => (int) $row['deals']];
        }

        return $used;
    }

    /**
     * @return Stage[]
     */
    public function getStagesByPipeline(int $pipelineId): array
    {
        return $this->findBy(
            ['pipeline' => $pipelineId],
            ['order' => 'ASC']
        );
    }

    /**
     * Stages of published (or only unpublished) pipelines, as "Pipeline > Stage" => id: stage names repeat between pipelines.
     *
     * @return array<string, int>
     */
    public function getChoices(bool $isPublished = true): array
    {
        /** @var array<array{id: int, name: string, pipeline: string}> $rows */
        $rows = $this->createQueryBuilder('st')
            ->select('st.id, st.name, p.name AS pipeline')
            ->join('st.pipeline', 'p')
            ->where('p.isPublished = :published')
            ->setParameter('published', $isPublished)
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->addOrderBy('st.order', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $choices = [];
        foreach ($rows as $row) {
            $label = $row['pipeline'].' > '.$row['name'];
            if (isset($choices[$label])) {
                $label .= ' ('.$row['id'].')';
            }
            $choices[$label] = $row['id'];
        }

        return $choices;
    }
}
