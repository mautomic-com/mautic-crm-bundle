<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Goal;
use MauticPlugin\MautomicCrmBundle\Entity\GoalRepository;
use MauticPlugin\MautomicCrmBundle\Model\ForecastModel;

/**
 * What people should win, and what they have won.
 *
 * A goal is always compared with deals in its own currency. Deals in others are listed, but never added.
 */
class SalesGoals
{
    /** Period to look at => [first day, months] */
    public const VIEWS = ['month', 'quarter', 'year', 'last_month', 'last_quarter', 'last_year'];

    public function __construct(
        private readonly GoalRepository $goals,
        private readonly ForecastModel $forecastModel,
        private readonly RecordVisibility $visibility,
    ) {
    }

    /**
     * The first day of a period and of the one after it.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    public static function getRange(string $view, \DateTimeImmutable $now): array
    {
        $isLast = str_starts_with($view, 'last_');
        $months = Goal::PERIODS[$isLast ? substr($view, 5) : $view] ?? 1;
        $month  = (int) $now->format('n');
        $start  = $now->setDate((int) $now->format('Y'), $month - ($month - 1) % $months, 1)->setTime(0, 0);
        if ($isLast) {
            $start = $start->modify("-{$months} months");
        }

        return [$start, $start->modify("+{$months} months")];
    }

    /**
     * Progress of everybody with a goal whose deals the current user may see, by the currency of the goal.
     *
     * @param string $view one of VIEWS
     *
     * @return array<string, array{goal: float, won: float, expected: float, people: list<array{id: int, name: string, goal: float, won: float, expected: float, others: array<string, float>}>}>
     */
    public function getProgress(string $view, \DateTimeImmutable $now = new \DateTimeImmutable()): array
    {
        [$start, $end] = self::getRange($view, $now);
        $won           = $this->forecastModel->getWonByPerson($start, $end);
        // The past brings no more deals
        $expected      = $end > $now ? $this->forecastModel->getWeightedByPerson($end) : [];

        $progress = [];
        foreach ($this->goals->findByUser($this->visibility->onlyOf('deals')) as $userId => $goals) {
            $amounts = [];
            for ($month = $start; $month < $end; $month = $month->modify('+1 month')) {
                $goal                          = self::getGoalOf($goals, $month);
                $amounts[$goal->getCurrency()] = ($amounts[$goal->getCurrency()] ?? 0) + $goal->getMonthly();
            }

            foreach (array_filter($amounts) as $currency => $amount) {
                $currency = (string) $currency;
                $progress[$currency] ??= ['goal' => 0.0, 'won' => 0.0, 'expected' => 0.0, 'people' => []];
                $person = [
                    'id'       => $userId,
                    'name'     => (string) $goals[0]->getUser()->getName(),
                    'goal'     => round($amount, 2),
                    'won'      => $won[$userId][$currency] ?? 0.0,
                    'expected' => $expected[$userId][$currency] ?? 0.0,
                    'others'   => array_filter(array_diff_key($won[$userId] ?? [], $amounts)),
                ];
                $progress[$currency]['people'][] = $person;
                foreach (['goal', 'won', 'expected'] as $number) {
                    $progress[$currency][$number] += $person[$number];
                }
            }
        }

        ksort($progress);
        foreach ($progress as &$group) {
            usort($group['people'], static fn (array $a, array $b): int => $b['won'] / $b['goal'] <=> $a['won'] / $a['goal'] ?: strnatcasecmp($a['name'], $b['name']));
        }

        return $progress;
    }

    /**
     * @return array<int, Goal> goals of this month by person, without finished ones
     */
    public function getCurrent(): array
    {
        $month = new \DateTimeImmutable('first day of this month midnight');
        $goals = array_map(static fn (array $goals): Goal => self::getGoalOf($goals, $month), $this->goals->findByUser());

        return array_filter($goals, static fn (Goal $goal): bool => $goal->getMonthly() > 0);
    }

    /**
     * Sets the goal from this month on. Months before keep the goal they had.
     */
    public function save(User $user, string $amount, string $currency, string $period): void
    {
        $month = new \DateTime('first day of this month midnight');
        $goals = $this->goals->findByUser((int) $user->getId())[(int) $user->getId()] ?? [];
        if ([] === $goals && 0.0 === (float) $amount) {
            return;
        }

        $last = end($goals);
        if (false !== $last && (float) $last->getAmount() === (float) $amount && (0.0 === (float) $amount || ($last->getCurrency() === $currency && $last->getPeriod() === $period))) {
            return;
        }

        $goal = false !== $last && $last->getSince()->format('Y-m-d') === $month->format('Y-m-d') ? $last : new Goal($user, $month);
        $this->goals->saveEntity($goal->set($amount, $currency, $period));
    }

    /**
     * The first goal counts for the months before it too, otherwise a goal set in March would make a year of ten months.
     *
     * @param non-empty-list<Goal> $goals the oldest first
     */
    private static function getGoalOf(array $goals, \DateTimeImmutable $month): Goal
    {
        $found = $goals[0];
        foreach ($goals as $goal) {
            if ($goal->getSince()->format('Y-m') <= $month->format('Y-m')) {
                $found = $goal;
            }
        }

        return $found;
    }
}
