<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mcp\Tool;

use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\NoteRepository;
use MauticPlugin\MautomicCrmBundle\Entity\TaskRepository;
use MauticPlugin\MautomicCrmBundle\Helper\DealFilters;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Mcp\Arguments;
use MauticPlugin\MautomicCrmBundle\Mcp\Records;
use MauticPlugin\MautomicCrmBundle\Mcp\ToolInterface;

final class ListDeals implements ToolInterface
{
    private const SORT = [
        'newest'     => ['d.dateAdded', 'DESC'],
        'amount'     => ['d.amount', 'DESC'],
        'close_date' => ['d.closeDate', 'ASC'],
        'stage_age'  => ['d.stageSince', 'ASC'],
    ];

    public function __construct(
        private readonly DealRepository $deals,
        private readonly TaskRepository $tasks,
        private readonly NoteRepository $notes,
        private readonly RecordVisibility $visibility,
        private readonly Records $records,
    ) {
    }

    public function getName(): string
    {
        return 'list_deals';
    }

    public function getTitle(): string
    {
        return 'List deals';
    }

    public function getDescription(): string
    {
        return 'Sales deals that match all given filters, with their number and total value in each currency. '
            .'Every deal has its stage, days in that stage, number of open tasks and the day of its last note, which shows the deals that have gone quiet. '
            .'Use stuck for open deals over the time limit of their stage, and get_deal for everything about one deal.';
    }

    public function getArguments(): array
    {
        return [
            'search'     => ['type' => 'string', 'description' => 'Part of the name of the deal.'],
            'status'     => ['type' => 'string', 'enum' => DealFilters::STATUSES],
            'pipeline'   => ['type' => 'string', 'description' => 'Name of the pipeline.'],
            'stage'      => ['type' => 'string', 'description' => 'Name of the stage.'],
            'owner'      => ['type' => 'string', 'description' => 'Name of the owner, or "me" for the person who asks.'],
            'company'    => ['type' => 'string', 'description' => 'Name of the company.'],
            'source'     => ['type' => 'string', 'description' => 'Source of the deal as the CRM has it, or "-" for deals without one.'],
            'stuck'      => ['type' => 'boolean', 'description' => 'true: only open deals over the time limit of their stage.'],
            'close_from' => ['type' => 'string', 'format' => 'date', 'description' => 'Expected close date on this day or later.'],
            'close_to'   => ['type' => 'string', 'format' => 'date', 'description' => 'Expected close date on this day or earlier.'],
            'amount_min' => ['type' => 'number', 'minimum' => 0],
            'amount_max' => ['type' => 'number', 'minimum' => 0],
            'sort'       => ['type' => 'string', 'enum' => array_keys(self::SORT), 'description' => 'newest by default; stage_age: the longest in their stage first.'],
            'limit'      => Arguments::LIMIT,
            'offset'     => Arguments::OFFSET,
        ];
    }

    public function call(array $arguments): array
    {
        $this->records->requireAccess('deals');

        $pipeline = isset($arguments['pipeline']) ? $this->records->findPipeline($arguments['pipeline']) : null;
        $amount   = static fn (?float $value): ?string => null === $value ? null : number_format($value, 2, '.', '');
        $filters  = DealFilters::fromQuery([
            'pipeline' => $pipeline?->getId(),
            'stage'    => isset($arguments['stage']) ? $this->records->findStage($arguments['stage'], $pipeline)->getId() : null,
            'status'   => $arguments['status'] ?? null,
            'owner'    => isset($arguments['owner']) ? $this->records->findOwner($arguments['owner']) : null,
            'company'  => isset($arguments['company']) ? $this->records->findCompany($arguments['company']) : null,
            'source'   => $arguments['source'] ?? null,
            'stuck'    => ($arguments['stuck'] ?? false) ? '1' : null,
            'from'     => $arguments['close_from'] ?? null,
            'to'       => $arguments['close_to'] ?? null,
            'min'      => $amount($arguments['amount_min'] ?? null),
            'max'      => $amount($arguments['amount_max'] ?? null),
        ]);
        [$column, $direction] = self::SORT[$arguments['sort'] ?? 'newest'];

        $ids = $this->deals->findIds($filters, $this->visibility->onlyOf('deals'), $arguments['search'] ?? null, $column, $direction);
        $page  = array_slice($ids, $arguments['offset'] ?? 0, $arguments['limit'] ?? 25);
        $deals = $this->deals->findForExport($page);
        $tasks = $this->visibility->canView('tasks') ? $this->tasks->countOpenByDeal($page, $this->visibility->onlyOf('tasks')) : null;
        $notes = $this->visibility->canView('notes') ? $this->notes->getLatestByDeal($page, $this->visibility->onlyOf('notes')) : null;

        $list = [];
        foreach ($page as $id) {
            $list[] = $this->records->describeDeal($deals[$id])
                + (null === $tasks ? [] : ['open_tasks' => $tasks[$id] ?? 0])
                + (null === $notes ? [] : ['last_note_at' => isset($notes[$id]) ? $notes[$id]->format('Y-m-d') : 'never']);
        }

        return [
            'total'  => count($ids),
            'totals' => $this->deals->sumByCurrency($ids),
            'shown'  => count($list),
            'deals'  => $list,
        ];
    }
}
