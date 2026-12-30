<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Report;

use Doctrine\DBAL\Connection;
use Mautic\LeadBundle\Model\CompanyReportData;
use Mautic\ReportBundle\Event\ReportBuilderEvent;
use Mautic\UserBundle\Entity\UserRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldRepository;
use MauticPlugin\MautomicCrmBundle\Entity\LostReasonRepository;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Helper\BuilderChoices;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a report about deals can show and filter by. The aliases of the tables are those of DealQuery.
 *
 * Mautic's report builder ignores the "formula" of a filter in "not equal", "empty" and "not empty". So the key of a
 * column is always a real column with the same meaning, also when a formula shows it in another way.
 */
final class DealColumns
{
    private const EQUALS = ['eq' => 'mautic.core.operator.equals', 'neq' => 'mautic.core.operator.notequals'];

    private const EQUALS_OR_EMPTY = self::EQUALS + ['empty' => 'mautic.core.operator.isempty', 'notEmpty' => 'mautic.core.operator.isnotempty'];

    /** Mautic offers "contains" and the like for numbers and days, too, and then fails on them */
    private const COMPARISONS = self::EQUALS_OR_EMPTY + [
        'gt'  => 'mautic.core.operator.greaterthan',
        'gte' => 'mautic.core.operator.greaterthanequals',
        'lt'  => 'mautic.core.operator.lessthan',
        'lte' => 'mautic.core.operator.lessthanequals',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly TranslatorInterface $translator,
        private readonly CompanyReportData $companyReportData,
        private readonly DealFieldRepository $dealFieldRepository,
        private readonly LostReasonRepository $lostReasonRepository,
        private readonly PipelineRepository $pipelineRepository,
        private readonly StageRepository $stageRepository,
        private readonly UserRepository $userRepository,
        private readonly BuilderChoices $builderChoices,
    ) {
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getColumns(ReportBuilderEvent $event): array
    {
        $columns = [
            'd.id' => [
                'label' => 'mautomic_crm.report.deal_id',
                'type'  => 'int',
                'alias' => 'deal_id',
                'link'  => 'mautic_mautomic_crm_deal_action',
            ],
            'd.name' => ['label' => 'mautomic_crm.deal.name', 'type' => 'string', 'alias' => 'deal_name'],
            // As text, because Mautic shows a number with four decimal places
            'd.amount'      => ['label' => 'mautomic_crm.deal.amount', 'type' => 'string', 'alias' => 'deal_amount'],
            'd.currency'    => ['label' => 'mautomic_crm.deal.currency', 'type' => 'string', 'alias' => 'deal_currency'],
            'p.name'        => ['label' => 'mautomic_crm.deal.pipeline', 'type' => 'string', 'alias' => 'deal_pipeline'],
            's.name'        => ['label' => 'mautomic_crm.deal.stage', 'type' => 'string', 'alias' => 'deal_stage'],
            's.probability' => ['label' => 'mautomic_crm.report.probability', 'type' => 'int', 'alias' => 'deal_probability'],
            's.stage_type'  => [
                'label'   => 'mautomic_crm.report.outcome',
                'type'    => 'string',
                'alias'   => 'deal_outcome',
                'formula' => $this->getOutcomeFormula(),
            ],
            'd.owner_id' => [
                'label' => 'mautomic_crm.deal.owner',
                'type'  => 'string',
                'alias' => 'deal_owner',
                // With the ID, so grouping keeps two people with the same name apart
                'formula' => "IF(d.owner_id IS NULL, NULL, CONCAT(u.first_name, ' ', u.last_name))",
            ],
            'd.source'       => ['label' => 'mautomic_crm.deal.source', 'type' => 'string', 'alias' => 'deal_source'],
            'lr.name'        => ['label' => 'mautomic_crm.deal.lost_reason', 'type' => 'string', 'alias' => 'deal_lost_reason'],
            'd.lost_comment' => ['label' => 'mautomic_crm.report.lost_comment', 'type' => 'string', 'alias' => 'deal_lost_comment'],
            'd.date_added'   => self::day('d.date_added', 'mautomic_crm.report.created', 'deal_created'),
            // As text, because Mautic would move a day without a time to another time zone, and leave out the year
            'd.close_date'  => ['label' => 'mautomic_crm.deal.close_date', 'type' => 'string', 'alias' => 'deal_close_date'],
            'd.closed_at'   => self::day('d.closed_at', 'mautomic_crm.report.closed_at', 'deal_closed_at'),
            'd.stage_since' => self::day('d.stage_since', 'mautomic_crm.report.stage_since', 'deal_stage_since'),
        ];

        foreach ($this->dealFieldRepository->getPublishedFields() as $field) {
            $columns[DealQuery::getFieldColumn((int) $field->getId())] = $this->getFieldColumn($field);
        }

        return $columns + $event->getLeadColumns('l.') + $this->getCompanyColumns();
    }

    /**
     * The same as the columns, but with lists to choose from and the real type of numbers and days.
     *
     * @param array<string, array<string, mixed>> $columns from getColumns()
     *
     * @return array<string, array<string, mixed>>
     */
    public function getFilters(array $columns): array
    {
        $filters                 = $columns;
        $filters['d.amount']     = ['type' => 'float', 'operators' => self::COMPARISONS] + $columns['d.amount'];
        $filters['d.close_date'] = ['type' => 'date', 'operators' => self::COMPARISONS] + $columns['d.close_date'];

        unset($filters['p.name'], $filters['s.name'], $filters['s.stage_type'], $filters['d.owner_id'], $filters['lr.name']);
        $filters['d.pipeline_id']    = self::select($columns['p.name'], array_flip($this->builderChoices->getChoices($this->pipelineRepository)));
        $filters['d.stage_id']       = self::select($columns['s.name'], array_flip($this->builderChoices->getChoices($this->stageRepository)));
        $filters['s.stage_type']     = self::select($columns['s.stage_type'], $this->getOutcomes());
        $filters['d.owner_id']       = self::select($columns['d.owner_id'], $this->getUsers(), true);
        $filters['d.lost_reason_id'] = self::select($columns['lr.name'], $this->getLostReasons(), true);

        foreach ($this->dealFieldRepository->getPublishedFields() as $field) {
            $column = DealQuery::getFieldColumn((int) $field->getId());
            if ('select' === $field->getType()) {
                $options          = $field->getSelectOptions();
                $filters[$column] = self::select($columns[$column], array_combine($options, $options), true);
            } elseif (in_array($field->getType(), ['number', 'date'], true)) {
                $filters[$column] = ['type' => 'number' === $field->getType() ? 'float' : 'date', 'operators' => self::COMPARISONS] + $columns[$column];
            }
        }

        return $filters;
    }

    /**
     * @return array<string, string>
     */
    private function getOutcomes(): array
    {
        $outcomes = [];
        foreach ([Stage::TYPE_OPEN, Stage::TYPE_WON, Stage::TYPE_LOST] as $type) {
            $outcomes[$type] = $this->translator->trans('mautomic_crm.stage.type.'.$type);
        }

        return $outcomes;
    }

    private function getOutcomeFormula(): string
    {
        $formula = 'CASE s.stage_type';
        foreach ($this->getOutcomes() as $type => $label) {
            $formula .= sprintf(' WHEN %s THEN %s', $this->connection->quote($type), $this->connection->quote($label));
        }

        return $formula.' END';
    }

    /**
     * @return array<int, string>
     */
    private function getUsers(): array
    {
        $users = [];
        foreach ($this->userRepository->getUserList('', 0) as $user) {
            $users[(int) $user['id']] = $user['firstName'].' '.$user['lastName'];
        }
        asort($users);

        return $users;
    }

    /**
     * @return array<int, string>
     */
    private function getLostReasons(): array
    {
        $reasons = [];
        foreach ($this->lostReasonRepository->findBy([], ['order' => 'ASC']) as $reason) {
            $reasons[(int) $reason->getId()] = (string) $reason->getName();
        }

        return $reasons;
    }

    /**
     * @return array<string, mixed>
     */
    private function getFieldColumn(DealField $field): array
    {
        $column = DealQuery::getFieldColumn((int) $field->getId());
        // Values are kept as text, and a cleared one can be an empty text
        $value = "NULLIF({$column}, '')";

        return [
            'label'   => (string) $field->getLabel(),
            'type'    => 'boolean' === $field->getType() ? 'bool' : 'string',
            'alias'   => 'deal_field_'.$field->getId(),
            'formula' => 'number' === $field->getType() ? "({$value} + 0)" : $value,
        ];
    }

    /**
     * The company of the deal, which can be another one than that of the contact.
     *
     * @return array<string, array<string, mixed>>
     */
    private function getCompanyColumns(): array
    {
        return array_filter(
            $this->companyReportData->getCompanyData(),
            static fn (string $column): bool => str_starts_with($column, 'comp.'),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * A time that is grouped by its day.
     *
     * @return array<string, string>
     */
    private static function day(string $column, string $label, string $alias): array
    {
        return ['label' => $label, 'type' => 'datetime', 'alias' => $alias, 'groupByFormula' => "DATE({$column})"];
    }

    /**
     * @param array<string, mixed>     $column
     * @param array<array-key, string> $list
     *
     * @return array<string, mixed>
     */
    private static function select(array $column, array $list, bool $canBeEmpty = false): array
    {
        return [
            'label'     => $column['label'],
            'alias'     => $column['alias'],
            'type'      => 'select',
            'list'      => $list,
            'operators' => $canBeEmpty ? self::EQUALS_OR_EMPTY : self::EQUALS,
        ];
    }
}
