<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Report;

use Doctrine\DBAL\Query\QueryBuilder;
use Mautic\CoreBundle\Helper\Chart\ChartQuery;
use Mautic\CoreBundle\Helper\Chart\LineChart;
use Mautic\CoreBundle\Helper\Chart\PieChart;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Graphs of the reports about deals. They get the query of the report, so its filters and permissions apply to them.
 */
final class DealGraphs
{
    public const CREATED        = 'mautomic_crm.report.graph.created';
    public const BY_STAGE       = 'mautomic_crm.report.graph.by_stage';
    public const WON_VALUE      = 'mautomic_crm.report.graph.won_value';
    public const WON_AND_LOST   = 'mautomic_crm.report.graph.won_and_lost';
    public const BY_LOST_REASON = 'mautomic_crm.report.graph.by_lost_reason';

    /** For deals by the day they were created */
    public const OF_ALL = [self::CREATED => 'line', self::BY_STAGE => 'pie'];

    /** For deals by the day they were won or lost */
    public const OF_CLOSED = [self::WON_VALUE => 'line', self::WON_AND_LOST => 'line', self::BY_LOST_REASON => 'pie'];

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<string, mixed> $options of the graph, with chartQuery, dateFrom and dateTo
     *
     * @return array<string, mixed>|null null for an unknown graph
     */
    public function draw(string $graph, QueryBuilder $reportQuery, array $options): ?array
    {
        $qb = clone $reportQuery;
        $qb->resetQueryParts(['select', 'groupBy', 'orderBy']);

        return match ($graph) {
            self::CREATED        => $this->line($graph, $options, [$this->translator->trans('mautomic_crm.deal.list') => $this->count($qb, 'date_added', $options)]),
            self::WON_VALUE      => $this->line($graph, $options, $this->getWonValue($qb, $options)),
            self::WON_AND_LOST   => $this->line($graph, $options, [
                $this->translator->trans('mautomic_crm.stage.type.won')  => $this->count(self::only($qb, Stage::TYPE_WON), 'closed_at', $options),
                $this->translator->trans('mautomic_crm.stage.type.lost') => $this->count(self::only($qb, Stage::TYPE_LOST), 'closed_at', $options),
            ]),
            self::BY_STAGE       => $this->pie($graph, $this->getStages($qb)),
            self::BY_LOST_REASON => $this->pie($graph, $this->getLostReasons($qb)),
            default              => null,
        };
    }

    /**
     * A line for each currency: adding euros to dollars would give a number that means nothing.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, array<int, mixed>>
     */
    private function getWonValue(QueryBuilder $qb, array $options): array
    {
        $won        = self::only($qb, Stage::TYPE_WON);
        $currencies = (clone $won)
            ->select("UPPER(COALESCE(d.currency, '')) AS code")
            ->groupBy('code')
            ->orderBy('COUNT(d.id)', 'DESC')
            ->addOrderBy('code', 'ASC')
            ->executeQuery()
            ->fetchFirstColumn();

        $lines = [];
        foreach ($currencies ?: [''] as $currency) {
            $inCurrency = (clone $won)
                ->andWhere("UPPER(COALESCE(d.currency, '')) = :graphCurrency")
                ->setParameter('graphCurrency', (string) $currency);
            $chartQuery = self::getChartQuery($options);
            $chartQuery->modifyTimeDataQuery($inCurrency, 'closed_at', 'd', 'd.amount', 'sum');

            $label         = '' === (string) $currency ? $this->translator->trans('mautomic_crm.report.no_currency') : (string) $currency;
            $lines[$label] = $chartQuery->loadAndBuildTimeData($inCurrency);
        }

        return $lines;
    }

    /**
     * @return array<string, int>
     */
    private function getStages(QueryBuilder $qb): array
    {
        $rows = $qb->select('p.id AS pipeline_id, p.name AS pipeline, s.name AS stage, COUNT(d.id) AS deals')
            ->groupBy('p.id, p.name, s.id, s.name, s.stage_order')
            ->orderBy('p.name')
            ->addOrderBy('p.id')
            ->addOrderBy('s.stage_order')
            ->executeQuery()
            ->fetchAllAssociative();

        $hasMore = count(array_unique(array_column($rows, 'pipeline_id'))) > 1;
        $slices  = [];
        foreach ($rows as $row) {
            $label          = $hasMore ? $row['pipeline'].' > '.$row['stage'] : (string) $row['stage'];
            $slices[$label] = ($slices[$label] ?? 0) + (int) $row['deals'];
        }

        return $slices;
    }

    /**
     * @return array<string, int>
     */
    private function getLostReasons(QueryBuilder $qb): array
    {
        $rows = self::only($qb, Stage::TYPE_LOST)
            ->select('lr.name AS reason, COUNT(d.id) AS deals')
            ->groupBy('lr.id, lr.name')
            ->orderBy('deals', 'DESC')
            ->addOrderBy('lr.name')
            ->executeQuery()
            ->fetchAllAssociative();

        $slices = [];
        foreach ($rows as $row) {
            $label          = $row['reason'] ?? $this->translator->trans('mautomic_crm.deal.lost_reason.none');
            $slices[$label] = ($slices[$label] ?? 0) + (int) $row['deals'];
        }

        return $slices;
    }

    private static function only(QueryBuilder $qb, string $outcome): QueryBuilder
    {
        return (clone $qb)->andWhere('s.stage_type = :graphOutcome')->setParameter('graphOutcome', $outcome);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<int, mixed>
     */
    private function count(QueryBuilder $qb, string $dateColumn, array $options): array
    {
        $chartQuery = self::getChartQuery($options);
        $chartQuery->modifyTimeDataQuery($qb, $dateColumn, 'd');

        return $chartQuery->loadAndBuildTimeData($qb);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function getChartQuery(array $options): ChartQuery
    {
        return clone $options['chartQuery'];
    }

    /**
     * @param array<string, mixed>             $options
     * @param array<string, array<int, mixed>> $lines   label => values
     *
     * @return array<string, mixed>
     */
    private function line(string $graph, array $options, array $lines): array
    {
        $chart = new LineChart(null, $options['dateFrom'], $options['dateTo']);
        foreach ($lines as $label => $values) {
            $chart->setDataset((string) $label, $values);
        }

        return ['name' => $graph, 'iconClass' => 'ri-line-chart-line'] + $chart->render();
    }

    /**
     * @param array<array-key, int> $slices label => deals
     *
     * @return array<string, mixed>
     */
    private function pie(string $graph, array $slices): array
    {
        $chart = new PieChart();
        foreach ($slices as $label => $deals) {
            $chart->setDataset((string) $label, $deals);
        }

        return ['name' => $graph, 'iconClass' => 'ri-pie-chart-line', 'data' => $chart->render()];
    }
}
