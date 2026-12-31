<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Report;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Helper\BuilderChoices;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The moves of deals to other stages, which a report shows next to the columns of the deal.
 *
 * They are joined as a query that has the names and days ready. As formulas of the report they would miss some filters
 * and split groups, because Mautic's report builder groups also by every column inside a formula.
 */
final class StageChangeColumns
{
    public const ALIAS = 'sc';

    public function __construct(
        private readonly Connection $connection,
        private readonly TranslatorInterface $translator,
        private readonly StageRepository $stageRepository,
        private readonly BuilderChoices $builderChoices,
    ) {
    }

    /**
     * @param array<string, array<string, mixed>> $dealColumns from DealColumns
     *
     * @return array<string, array<string, mixed>>
     */
    public function getColumns(array $dealColumns): array
    {
        // The deal is shown as it is now, so its stage is often not the one of the move
        $dealColumns['s.name']['label'] = 'mautomic_crm.report.current_stage';

        return [
            'sc.changed_at' => DealColumns::day('sc.changed_at', 'mautomic_crm.report.moved_at', 'move_date'),
            'sc.from_stage' => ['label' => 'mautomic_crm.report.from_stage', 'type' => 'string', 'alias' => 'move_from_stage'],
            'sc.to_stage'   => ['label' => 'mautomic_crm.report.to_stage', 'type' => 'string', 'alias' => 'move_to_stage'],
            'sc.days'       => ['label' => 'mautomic_crm.report.days_in_stage', 'type' => 'int', 'alias' => 'move_days'],
            'sc.moved_by'   => ['label' => 'mautomic_crm.report.moved_by', 'type' => 'string', 'alias' => 'move_by'],
        ] + $dealColumns;
    }

    /**
     * @param array<string, array<string, mixed>> $columns     from getColumns()
     * @param array<string, array<string, mixed>> $dealFilters from DealColumns
     *
     * @return array<string, array<string, mixed>>
     */
    public function getFilters(array $columns, array $dealFilters): array
    {
        $stages = array_flip($this->builderChoices->getChoices($this->stageRepository));

        $dealFilters['d.stage_id']['label'] = $columns['s.name']['label'];

        return [
            'sc.changed_at'    => $columns['sc.changed_at'],
            // "Empty" finds stages that were deleted
            'sc.from_stage_id' => DealColumns::select($columns['sc.from_stage'], $stages, true),
            'sc.to_stage_id'   => DealColumns::select($columns['sc.to_stage'], $stages, true),
            'sc.days'          => ['operators' => DealColumns::COMPARISONS] + $columns['sc.days'],
            'sc.moved_by'      => $columns['sc.moved_by'],
        ] + $dealFilters;
    }

    /**
     * One row for each move. Joins it to the deals of DealQuery, so their permissions apply.
     */
    public function join(QueryBuilder $qb): void
    {
        $campaign = $this->connection->quote($this->translator->trans('mautomic_crm.deal.timeline.campaign'));
        $nobody   = $this->connection->quote($this->translator->trans('mautomic_crm.deal.timeline.nobody'));
        $changes  = MAUTIC_TABLE_PREFIX.'mautomic_deal_stage_changes';
        $stages   = MAUTIC_TABLE_PREFIX.'mautomic_stages';

        // A stage has its present name, as on the dashboard, and a deleted one the name it had.
        // Days are counted as on the dashboard, too, see ForecastModel::getStageTimes().
        $moves = "SELECT c.deal_id, c.changed_at, c.from_stage_id, c.to_stage_id,
                COALESCE(fs.name, c.from_name) AS from_stage,
                COALESCE(ts.name, c.to_name) AS to_stage,
                DATEDIFF(c.changed_at, c.from_since) AS days,
                CASE
                    WHEN c.changed_by_user IS NULL THEN {$nobody}
                    WHEN c.changed_by IS NULL THEN REPLACE({$campaign}, '%name%', c.changed_by_user)
                    ELSE c.changed_by_user
                END AS moved_by
            FROM {$changes} c
            LEFT JOIN {$stages} fs ON fs.id = c.from_stage_id
            LEFT JOIN {$stages} ts ON ts.id = c.to_stage_id";

        $qb->innerJoin('d', "({$moves})", self::ALIAS, self::ALIAS.'.deal_id = d.id');
    }
}
