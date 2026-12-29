<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Model;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;

/**
 * The numbers of the sales dashboard and the forecast API.
 *
 * They cover only the deals the current user may see, and only one currency at a time: adding euros to dollars
 * would give a number that means nothing. A deal without a currency counts under ''.
 */
class ForecastModel
{
    public function __construct(
        private EntityManagerInterface $em,
        private DealRepository $dealRepository,
        private RecordVisibility $visibility,
    ) {
    }

    /**
     * Currencies of the deals with the number of deals in each, the most used one first.
     *
     * @return array<string, int>
     */
    public function getCurrencies(?int $pipelineId = null): array
    {
        $rows = $this->deals($pipelineId, null)
            ->select("UPPER(COALESCE(d.currency, '')) AS code, COUNT(d.id) AS cnt")
            ->groupBy('code')
            ->orderBy('cnt', 'DESC')
            ->addOrderBy('code', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $currencies = [];
        foreach ($rows as $row) {
            $currencies[(string) $row['code']] = (int) $row['cnt'];
        }

        return $currencies;
    }

    /**
     * The requested currency if there are deals in it, otherwise the most used one.
     *
     * @param array<string, int> $currencies from getCurrencies()
     */
    public function chooseCurrency(array $currencies, ?string $requested): string
    {
        $requested = null === $requested ? null : strtoupper($requested);

        return null !== $requested && isset($currencies[$requested]) ? $requested : (string) array_key_first($currencies);
    }

    /**
     * @return array{count: int, value: float, weighted: float}
     */
    public function getOpenDeals(?int $pipelineId, string $currency): array
    {
        $row = $this->deals($pipelineId, $currency, Stage::TYPE_OPEN)
            ->select('COUNT(d.id) AS cnt, COALESCE(SUM(d.amount), 0) AS total, COALESCE(SUM(d.amount * st.probability / 100), 0) AS weighted')
            ->getQuery()
            ->getSingleResult();

        return [
            'count'    => (int) $row['cnt'],
            'value'    => (float) $row['total'],
            'weighted' => (float) $row['weighted'],
        ];
    }

    /**
     * Deals won or lost this month.
     *
     * @return array{count: int, value: float}
     */
    public function getClosedThisMonth(string $type, ?int $pipelineId, string $currency): array
    {
        $row = $this->deals($pipelineId, $currency, $type)
            ->select('COUNT(d.id) AS cnt, COALESCE(SUM(d.amount), 0) AS total')
            ->andWhere('d.closedAt >= :monthStart')
            ->setParameter('monthStart', new \DateTime('first day of this month midnight'))
            ->getQuery()
            ->getSingleResult();

        return ['count' => (int) $row['cnt'], 'value' => (float) $row['total']];
    }

    public function getAvgDealSize(?int $pipelineId, string $currency): float
    {
        return (float) $this->deals($pipelineId, $currency, Stage::TYPE_WON)
            ->select('COALESCE(AVG(d.amount), 0)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Average days from creation to winning the deal.
     */
    public function getAvgSalesCycle(?int $pipelineId, string $currency): float
    {
        return round((float) $this->deals($pipelineId, $currency, Stage::TYPE_WON)
            ->select('AVG(DATE_DIFF(d.closedAt, d.dateAdded))')
            ->getQuery()
            ->getSingleScalarResult(), 1);
    }

    /**
     * Deals by stage: count and value per stage, in the order of the pipelines and their stages.
     *
     * @return array<int, array{id: int, name: string, pipeline: string, type: string, probability: int, count: int, value: float}>
     */
    public function getDealsByStage(?int $pipelineId, string $currency): array
    {
        $rows = $this->deals($pipelineId, $currency)
            ->select('st.id, st.name, st.type, st.probability, st.order AS stageOrder, p.name AS pipeline, COUNT(d.id) AS cnt, COALESCE(SUM(d.amount), 0) AS total')
            ->innerJoin('st.pipeline', 'p')
            ->groupBy('st.id, st.name, st.type, st.probability, st.order, p.id, p.name')
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->addOrderBy('st.order', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'pipeline'    => (string) $row['pipeline'],
            'type'        => (string) $row['type'],
            'probability' => (int) $row['probability'],
            'count'       => (int) $row['cnt'],
            'value'       => (float) $row['total'],
        ], $rows);
    }

    /**
     * Won revenue per month for the last 12 months.
     *
     * @return array<int, array{month: string, revenue: float, count: int}>
     */
    public function getRevenueOverTime(?int $pipelineId, string $currency): array
    {
        $start = self::getYearStart();
        $rows  = $this->deals($pipelineId, $currency, Stage::TYPE_WON)
            ->select('d.closedAt, d.amount')
            ->andWhere('d.closedAt >= :start')
            ->setParameter('start', \DateTime::createFromImmutable($start))
            ->getQuery()
            ->getArrayResult();

        // Grouped here and not in the database, which keeps UTC: a deal won just after midnight belongs to the new month
        $months = [];
        for ($i = 0; $i < 12; ++$i) {
            $month          = $start->modify("+{$i} months")->format('Y-m');
            $months[$month] = ['month' => $month, 'revenue' => 0.0, 'count' => 0];
        }
        foreach ($rows as $row) {
            $month = $row['closedAt']->format('Y-m');
            if (isset($months[$month])) {
                $months[$month]['revenue'] += (float) $row['amount'];
                ++$months[$month]['count'];
            }
        }

        return array_values($months);
    }

    /**
     * Where the deals won in the last 12 months came from, the highest value first. The sum is the sum of getRevenueOverTime().
     *
     * @return array<int, array{name: string|null, count: int, value: float}> a null name means an unknown source
     */
    public function getWonBySource(?int $pipelineId, string $currency): array
    {
        $rows = $this->deals($pipelineId, $currency, Stage::TYPE_WON)
            ->select('d.source AS name, COUNT(d.id) AS cnt, COALESCE(SUM(d.amount), 0) AS total')
            ->andWhere('d.closedAt >= :start')
            ->setParameter('start', \DateTime::createFromImmutable(self::getYearStart()))
            ->groupBy('d.source')
            ->orderBy('total', 'DESC')
            ->addOrderBy('cnt', 'DESC')
            ->addOrderBy('d.source', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'name'  => $row['name'],
            'count' => (int) $row['cnt'],
            'value' => (float) $row['total'],
        ], $rows);
    }

    /**
     * What everybody won in a period, see getPermissionUser() of the deal for whose deal it is.
     *
     * @return array<int, array<string, float>> person => currency => value
     */
    public function getWonByPerson(\DateTimeInterface $from, \DateTimeInterface $until): array
    {
        return $this->sumByPerson($this->deals(null, null, Stage::TYPE_WON)
            ->select('SUM(d.amount) AS total')
            ->andWhere('d.closedAt >= :from')
            ->andWhere('d.closedAt < :until')
            ->setParameter('from', \DateTime::createFromInterface($from))
            ->setParameter('until', \DateTime::createFromInterface($until)));
    }

    /**
     * Open deals planned to close before this day, weighted by the probability of their stage.
     *
     * @return array<int, array<string, float>> person => currency => value
     */
    public function getWeightedByPerson(\DateTimeInterface $until): array
    {
        return $this->sumByPerson($this->deals(null, null, Stage::TYPE_OPEN)
            ->select('SUM(d.amount * st.probability / 100) AS total')
            ->andWhere('d.closeDate < :until')
            ->setParameter('until', $until->format('Y-m-d')));
    }

    /**
     * @return array<int, array<string, float>>
     */
    private function sumByPerson(QueryBuilder $qb): array
    {
        $rows = $qb->addSelect('COALESCE(IDENTITY(d.owner), d.createdBy) AS person', "UPPER(COALESCE(d.currency, '')) AS code")
            ->groupBy('person', 'code')
            ->getQuery()
            ->getArrayResult();

        $sums = [];
        foreach ($rows as $row) {
            $sums[(int) $row['person']][(string) $row['code']] = (float) $row['total'];
        }

        return $sums;
    }

    /**
     * How long deals stayed in the open stages they left in the last 12 months, in the order of the stages.
     *
     * @return array<int, array{id: int, name: string, pipeline: string, limit: int|null, count: int, days: float}>
     */
    public function getStageTimes(?int $pipelineId, string $currency): array
    {
        $rows = $this->deals($pipelineId, $currency)
            ->select('fs.id, fs.name, fs.dayLimit, fs.order AS stageOrder, p.id AS pipelineId, p.name AS pipeline, COUNT(c.id) AS cnt, AVG(DATE_DIFF(c.changedAt, c.fromSince)) AS days')
            ->innerJoin(DealStageChange::class, 'c', 'WITH', 'c.deal = d')
            ->innerJoin('c.fromStage', 'fs')
            ->innerJoin('fs.pipeline', 'p')
            ->andWhere('fs.pipeline = d.pipeline')
            ->andWhere('fs.type = :open')
            ->andWhere('c.fromSince IS NOT NULL')
            ->andWhere('c.changedAt >= :start')
            ->setParameter('open', Stage::TYPE_OPEN)
            ->setParameter('start', \DateTime::createFromImmutable(self::getYearStart()))
            ->groupBy('fs.id, fs.name, fs.dayLimit, fs.order, p.id, p.name')
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->addOrderBy('fs.order', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'id'       => (int) $row['id'],
            'name'     => (string) $row['name'],
            'pipeline' => (string) $row['pipeline'],
            'limit'    => $row['dayLimit'],
            'count'    => (int) $row['cnt'],
            'days'     => round((float) $row['days'], 1),
        ], $rows);
    }

    /**
     * Open deals over the limit of their stage, in all currencies.
     */
    public function countStuckDeals(?int $pipelineId): int
    {
        $qb = $this->deals($pipelineId, null)->select('COUNT(d.id)');
        $this->dealRepository->addStuckCondition($qb);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * The last 12 months, this one included.
     */
    private static function getYearStart(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('first day of this month midnight -11 months');
    }

    /**
     * At-risk deals: still open after their close date.
     *
     * @return Deal[]
     */
    public function getAtRiskDeals(?int $pipelineId, string $currency, int $limit = 10): array
    {
        return $this->deals($pipelineId, $currency, Stage::TYPE_OPEN)
            ->select('d', 'st', 'o')
            ->leftJoin('d.owner', 'o')
            ->andWhere('d.closeDate < :today')
            ->setParameter('today', new \DateTime('today'), 'date')
            ->orderBy('d.closeDate', 'ASC')
            ->addOrderBy('d.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Top deals: largest open deals.
     *
     * @return Deal[]
     */
    public function getTopDeals(?int $pipelineId, string $currency, int $limit = 10): array
    {
        return $this->deals($pipelineId, $currency, Stage::TYPE_OPEN)
            ->select('d', 'st', 'o')
            ->leftJoin('d.owner', 'o')
            ->orderBy('d.amount', 'DESC')
            ->addOrderBy('d.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Deals changed last.
     *
     * @return Deal[]
     */
    public function getRecentDeals(?int $pipelineId, string $currency, int $limit = 10): array
    {
        return $this->deals($pipelineId, $currency)
            ->select('d', 'st', 'COALESCE(d.dateModified, d.dateAdded) AS HIDDEN changed')
            ->orderBy('changed', 'DESC')
            ->addOrderBy('d.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Why deals were lost in the last 12 months, the most common reason first.
     *
     * @return array<int, array{name: string|null, count: int, percent: int}> a null name means that no reason was given
     */
    public function getLostReasons(?int $pipelineId, string $currency): array
    {
        $rows = $this->deals($pipelineId, $currency, Stage::TYPE_LOST)
            ->select('lr.name, COUNT(d.id) AS cnt')
            ->leftJoin('d.lostReason', 'lr')
            ->andWhere('d.closedAt >= :start')
            ->setParameter('start', \DateTime::createFromImmutable(self::getYearStart()))
            ->groupBy('lr.id, lr.name')
            ->orderBy('cnt', 'DESC')
            ->addOrderBy('lr.name', 'ASC')
            ->getQuery()
            ->getArrayResult();
        $total = array_sum(array_column($rows, 'cnt'));

        return array_map(static fn (array $row): array => [
            'name'    => $row['name'],
            'count'   => (int) $row['cnt'],
            'percent' => (int) round($row['cnt'] / $total * 100),
        ], $rows);
    }

    /**
     * @return array<string, int|float>
     */
    public function getKpis(?int $pipelineId, string $currency): array
    {
        $open   = $this->getOpenDeals($pipelineId, $currency);
        $won    = $this->getClosedThisMonth(Stage::TYPE_WON, $pipelineId, $currency);
        $lost   = $this->getClosedThisMonth(Stage::TYPE_LOST, $pipelineId, $currency);
        $closed = $won['count'] + $lost['count'];

        return [
            'open_deals_count'  => $open['count'],
            'open_deals_value'  => $open['value'],
            'weighted_forecast' => $open['weighted'],
            'won_count'         => $won['count'],
            'won_value'         => $won['value'],
            'lost_count'        => $lost['count'],
            'lost_value'        => $lost['value'],
            'win_rate'          => 0 === $closed ? 0.0 : round($won['count'] / $closed * 100, 1),
            'avg_deal_size'     => $this->getAvgDealSize($pipelineId, $currency),
            'avg_sales_cycle'   => $this->getAvgSalesCycle($pipelineId, $currency),
        ];
    }

    /**
     * Get all forecast data for the API.
     *
     * @return array<string, mixed>
     */
    public function getForecastData(?int $pipelineId = null, ?string $requestedCurrency = null): array
    {
        $currencies = $this->getCurrencies($pipelineId);
        $currency   = $this->chooseCurrency($currencies, $requestedCurrency);
        $byStage    = $this->getDealsByStage($pipelineId, $currency);

        return [
            'currency'          => $currency,
            // An object also when it is empty or has only one key
            'currencies'        => (object) $currencies,
            'kpis'              => $this->getKpis($pipelineId, $currency),
            'funnel'            => array_map(static fn (array $stage): array => array_intersect_key($stage, array_flip(['name', 'count', 'value', 'probability'])), $byStage),
            'revenue_over_time' => $this->getRevenueOverTime($pipelineId, $currency),
            'deals_by_stage'    => $byStage,
            'won_by_source'     => $this->getWonBySource($pipelineId, $currency),
        ];
    }

    /**
     * Published deals the current user may see.
     *
     * @param string|null $currency null for every currency
     * @param string|null $type     only deals in stages of this type
     */
    private function deals(?int $pipelineId, ?string $currency, ?string $type = null): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()
            ->from(Deal::class, 'd')
            ->innerJoin('d.stage', 'st')
            ->where('d.isPublished = :published')
            ->setParameter('published', true);

        if (null !== $pipelineId) {
            $qb->andWhere('d.pipeline = :pipelineId')->setParameter('pipelineId', $pipelineId);
        }

        if (null !== $currency) {
            $qb->andWhere("COALESCE(d.currency, '') = :currency")->setParameter('currency', $currency);
        }

        if (null !== $type) {
            $qb->andWhere('st.type = :type')->setParameter('type', $type);
        }

        $this->dealRepository->addOwnerCondition($qb, $this->visibility->onlyOf('deals'));

        return $qb;
    }
}
