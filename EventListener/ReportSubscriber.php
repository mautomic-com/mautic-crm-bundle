<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\DashboardBundle\DashboardEvents;
use Mautic\DashboardBundle\Event\WidgetDetailEvent;
use Mautic\ReportBundle\Entity\Report;
use Mautic\ReportBundle\Entity\ReportRepository;
use Mautic\ReportBundle\Event\ReportBuilderEvent;
use Mautic\ReportBundle\Event\ReportEvent;
use Mautic\ReportBundle\Event\ReportGeneratorEvent;
use Mautic\ReportBundle\Event\ReportGraphEvent;
use Mautic\ReportBundle\ReportEvents;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Report\DealColumns;
use MauticPlugin\MautomicCrmBundle\Report\DealGraphs;
use MauticPlugin\MautomicCrmBundle\Report\DealQuery;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Deals as a data source of Mautic's reports.
 *
 * The dates at the top of a report are about one column only. So there are two sources: all deals by the day they were
 * created, and closed deals by the day they were won or lost. With one, "won this quarter" would miss older deals.
 */
final class ReportSubscriber implements EventSubscriberInterface
{
    public const DEALS  = 'mautomic_crm.deals';
    public const CLOSED = 'mautomic_crm.deals.closed';

    private const GROUP = 'mautomic_crm';

    public function __construct(
        private readonly DealColumns $columns,
        private readonly DealQuery $query,
        private readonly DealGraphs $graphs,
        private readonly ReportRepository $reportRepository,
        private readonly UserHelper $userHelper,
    ) {
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ReportEvents::REPORT_ON_BUILD          => ['onReportBuilder', 0],
            ReportEvents::REPORT_ON_GENERATE       => ['onReportGenerate', 0],
            ReportEvents::REPORT_ON_GRAPH_GENERATE => ['onReportGraphGenerate', 0],
            ReportEvents::REPORT_PRE_SAVE          => ['onReportPreSave', 0],
            // Before Mautic looks into the cache of the widget
            DashboardEvents::DASHBOARD_ON_MODULE_DETAIL_GENERATE => ['onWidgetDetailGenerate', 10],
        ];
    }

    public function onReportBuilder(ReportBuilderEvent $event): void
    {
        if (!$event->checkContext([self::DEALS, self::CLOSED])) {
            return;
        }

        $columns = $this->columns->getColumns($event);
        $filters = $this->columns->getFilters($columns);
        foreach ([self::DEALS => DealGraphs::OF_ALL, self::CLOSED => DealGraphs::OF_CLOSED] as $source => $graphs) {
            // The first one ends the event when a single source is asked for, but both are complete by then
            $event->addTable($source, ['display_name' => 'mautic.report.source.'.$source, 'columns' => $columns, 'filters' => $filters], self::GROUP);
            foreach ($graphs as $graph => $type) {
                $event->addGraph($source, $type, $graph);
            }
        }
    }

    public function onReportGenerate(ReportGeneratorEvent $event): void
    {
        if (!self::isAboutDeals($event->getReport())) {
            return;
        }

        $qb = $event->getQueryBuilder();
        $this->query->build($qb, $event->getReport());

        if (self::CLOSED === $event->getReport()->getSource()) {
            $qb->andWhere('s.stage_type <> :openStage')->setParameter('openStage', Stage::TYPE_OPEN);
            $event->applyDateFiltersWithoutNullValues($qb, 'closed_at', 'd');
        } else {
            $event->applyDateFilters($qb, 'date_added', 'd');
        }

        $event->setContentTemplate('@MautomicCrm/Report/details.html.twig');
    }

    public function onReportGraphGenerate(ReportGraphEvent $event): void
    {
        if (!self::isAboutDeals($event->getReport())) {
            return;
        }

        foreach ($event->getRequestedGraphs() as $graph) {
            $data = $this->graphs->draw($graph, $event->getQueryBuilder(), $event->getOptions($graph));
            if (null !== $data) {
                $event->setGraph($graph, $data);
            }
        }
    }

    /**
     * A report that adds up amounts gets a row for each currency, unless it is about one currency only.
     */
    public function onReportPreSave(ReportEvent $event): void
    {
        $report = $event->getReport();
        if (!self::isAboutDeals($report) || !self::addsUpAmounts($report) || self::hasOneCurrency($report)) {
            return;
        }

        if (!in_array('d.currency', $report->getGroupBy(), true)) {
            $report->setGroupBy([...$report->getGroupBy(), 'd.currency']);
        }
        if (!in_array('d.currency', $report->getColumns(), true)) {
            $report->setColumns([...$report->getColumns(), 'd.currency']);
        }
    }

    /**
     * Mautic keeps the content of a widget for a few minutes, and gives it to everybody with the same widget. With deals
     * in it, everybody needs their own.
     */
    public function onWidgetDetailGenerate(WidgetDetailEvent $event): void
    {
        $params = $event->getWidget()->getParams();
        if ('report' !== $event->getType() || !isset($params['graph'])) {
            return;
        }

        $report = $this->reportRepository->find((int) explode(':', (string) $params['graph'])[0]);
        if ($report instanceof Report && self::isAboutDeals($report)) {
            $event->getWidget()->setParams(['mautomicCrmUser' => $this->userHelper->getUser()?->getId()] + $params);
        }
    }

    private static function isAboutDeals(Report $report): bool
    {
        return in_array($report->getSource(), [self::DEALS, self::CLOSED], true);
    }

    private static function addsUpAmounts(Report $report): bool
    {
        foreach ($report->getAggregators() as $aggregator) {
            if ('d.amount' === $aggregator['column'] && 'COUNT' !== $aggregator['function']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every deal in the report has the same currency, whatever its reader chooses in the filters.
     */
    private static function hasOneCurrency(Report $report): bool
    {
        $hasOne = false;
        foreach ((array) $report->getFilters() as $filter) {
            if ('or' === ($filter['glue'] ?? 'and')) {
                return false;
            }
            if ('d.currency' === $filter['column'] && 'eq' === $filter['condition'] && empty($filter['dynamic']) && '' !== trim((string) $filter['value'])) {
                $hasOne = true;
            }
        }

        return $hasOne;
    }
}
