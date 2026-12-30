<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Report;

use Doctrine\DBAL\Query\QueryBuilder;
use Mautic\ReportBundle\Entity\Report;
use MauticPlugin\MautomicCrmBundle\Helper\ReportVisibility;

/**
 * The deals of a report: only published ones, as on the sales dashboard, and only those the reader may see.
 */
final class DealQuery
{
    /** Custom fields are joined as "cf" with the ID of the field */
    private const FIELD_ALIAS = 'cf';

    public function __construct(
        private readonly ReportVisibility $visibility,
    ) {
    }

    /**
     * The column with the value of a custom field.
     */
    public static function getFieldColumn(int $fieldId): string
    {
        return self::FIELD_ALIAS.$fieldId.'.value';
    }

    public function build(QueryBuilder $qb, Report $report): void
    {
        $qb->from(MAUTIC_TABLE_PREFIX.'mautomic_deals', 'd')
            ->innerJoin('d', MAUTIC_TABLE_PREFIX.'mautomic_stages', 's', 's.id = d.stage_id')
            ->innerJoin('d', MAUTIC_TABLE_PREFIX.'mautomic_pipelines', 'p', 'p.id = d.pipeline_id')
            ->leftJoin('d', MAUTIC_TABLE_PREFIX.'mautomic_lost_reasons', 'lr', 'lr.id = d.lost_reason_id')
            ->leftJoin('d', MAUTIC_TABLE_PREFIX.'users', 'u', 'u.id = d.owner_id')
            ->leftJoin('d', MAUTIC_TABLE_PREFIX.'leads', 'l', 'l.id = d.contact_id')
            ->leftJoin('d', MAUTIC_TABLE_PREFIX.'companies', 'comp', 'comp.id = d.company_id')
            ->andWhere('d.is_published = 1');

        foreach ($this->getUsedFields($report) as $fieldId) {
            $alias = self::FIELD_ALIAS.$fieldId;
            $qb->leftJoin('d', MAUTIC_TABLE_PREFIX.'mautomic_deal_field_values', $alias, "{$alias}.deal_id = d.id AND {$alias}.field_id = {$fieldId}");
        }

        $userId = $this->visibility->getDealsOf($report);
        if (ReportVisibility::NOBODY === $userId) {
            $qb->andWhere('1 = 0');
        } elseif (null !== $userId) {
            // As in OwnRecordsTrait
            $qb->andWhere('COALESCE(d.owner_id, d.created_by) = :dealsOfUser')->setParameter('dealsOfUser', $userId);
        }
    }

    /**
     * Also fields that aren't published any more: Mautic keeps the filters of a saved report.
     *
     * @return int[]
     */
    private function getUsedFields(Report $report): array
    {
        $columns = array_merge(
            $report->getSelectAndAggregatorAndOrderAndGroupByColumns(),
            array_column((array) $report->getFilters(), 'column')
        );

        $ids = [];
        foreach ($columns as $column) {
            if (1 === preg_match('/^'.self::FIELD_ALIAS.'(\d+)\.value$/', (string) $column, $matches)) {
                $ids[(int) $matches[1]] = (int) $matches[1];
            }
        }

        return array_values($ids);
    }
}
