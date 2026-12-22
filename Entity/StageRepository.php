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
