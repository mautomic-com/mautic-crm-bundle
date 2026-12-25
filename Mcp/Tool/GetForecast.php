<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mcp\Tool;

use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Helper\SalesGoals;
use MauticPlugin\MautomicCrmBundle\Mcp\Records;
use MauticPlugin\MautomicCrmBundle\Mcp\ToolException;
use MauticPlugin\MautomicCrmBundle\Mcp\ToolInterface;
use MauticPlugin\MautomicCrmBundle\Model\ForecastModel;

final class GetForecast implements ToolInterface
{
    public function __construct(
        private readonly ForecastModel $forecast,
        private readonly SalesGoals $goals,
        private readonly RecordVisibility $visibility,
        private readonly Records $records,
    ) {
    }

    public function getName(): string
    {
        return 'get_forecast';
    }

    public function getTitle(): string
    {
        return 'Sales forecast';
    }

    public function getDescription(): string
    {
        return 'The numbers of the sales dashboard in one currency: open deals by stage and their value weighted by probability, won and lost deals this month, '
            .'won value in each of the last 12 months, sources, reasons for lost deals, average days in each stage, overdue and stuck deals, and sales goals with the progress of each person.';
    }

    public function getArguments(): array
    {
        return [
            'pipeline'     => ['type' => 'string', 'description' => 'Name of the pipeline; all of them by default. Goals always cover all pipelines.'],
            'currency'     => ['type' => 'string', 'description' => 'Three letters; the most used one by default. Values in different currencies are never added.'],
            'goals_period' => ['type' => 'string', 'enum' => SalesGoals::VIEWS, 'description' => 'month (this one) by default.'],
        ];
    }

    public function call(array $arguments): array
    {
        $this->records->requireAccess('deals');

        $pipelineId = isset($arguments['pipeline']) ? $this->records->findPipeline($arguments['pipeline'])->getId() : null;
        $currencies = $this->forecast->getCurrencies($pipelineId);
        $wanted     = isset($arguments['currency']) ? strtoupper($arguments['currency']) : null;
        if (null !== $wanted && !isset($currencies[$wanted])) {
            throw new ToolException(sprintf('There are no deals in %s. Currencies: %s.', $wanted, implode(', ', array_filter(array_keys($currencies))) ?: 'none'));
        }
        $currency = $this->forecast->chooseCurrency($currencies, $wanted);
        $period   = $arguments['goals_period'] ?? 'month';

        $goals = [];
        foreach ($this->goals->getProgress($period) as $code => $group) {
            $goals[] = [
                'currency' => $code,
                'goal'     => $group['goal'],
                'won'      => $group['won'],
                'expected' => $group['expected'],
                'people'   => array_map(static fn (array $person): array => array_intersect_key($person, array_flip(['name', 'goal', 'won', 'expected'])), $group['people']),
            ];
        }

        return [
            'currency'          => $currency,
            'other_currencies'  => array_values(array_diff(array_filter(array_keys($currencies)), [$currency])),
            'only_own_deals'    => null !== $this->visibility->onlyOf('deals'),
            'this_month'        => $this->forecast->getKpis($pipelineId, $currency),
            'open_by_stage'     => array_values(array_map(
                static fn (array $stage): array => array_intersect_key($stage, array_flip(['pipeline', 'name', 'probability', 'count', 'value'])),
                array_filter($this->forecast->getDealsByStage($pipelineId, $currency), static fn (array $stage): bool => Stage::TYPE_OPEN === $stage['type'])
            )),
            'won_by_month'      => $this->forecast->getRevenueOverTime($pipelineId, $currency),
            'won_by_source'     => $this->forecast->getWonBySource($pipelineId, $currency),
            'lost_reasons'      => $this->forecast->getLostReasons($pipelineId, $currency),
            'average_stage_days' => array_map(
                static fn (array $stage): array => array_intersect_key($stage, array_flip(['pipeline', 'name', 'days', 'count'])),
                $this->forecast->getStageTimes($pipelineId, $currency)
            ),
            'stuck_deals'       => $this->forecast->countStuckDeals($pipelineId),
            'overdue_deals'     => array_map(fn (Deal $deal): array => $this->records->describeDeal($deal), $this->forecast->getAtRiskDeals($pipelineId, $currency)),
            'goals_period'      => $period,
            'goals'             => $goals,
        ];
    }
}
