<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Goal;
use MauticPlugin\MautomicCrmBundle\Helper\SalesGoals;
use MauticPlugin\MautomicCrmBundle\Import\ImportException;
use MauticPlugin\MautomicCrmBundle\Import\ValueParser;
use MauticPlugin\MautomicCrmBundle\Model\ForecastModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Goals of the whole team on one page.
 */
class GoalController extends CommonController
{
    public const CSRF_TOKEN_ID = 'mautomic_crm_goals';

    private SalesGoals $goals;

    private UserRepository $users;

    private ForecastModel $forecastModel;

    #[Required]
    public function autowireGoalController(SalesGoals $goals, UserRepository $users, ForecastModel $forecastModel): void
    {
        $this->goals         = $goals;
        $this->users         = $users;
        $this->forecastModel = $forecastModel;
    }

    public function indexAction(Request $request): Response
    {
        if (!$this->security->isGranted('mautomic_crm:goals:enable')) {
            $this->throwAccessDenied();
        }

        $goals  = $this->goals->getCurrent();
        $people = $this->getPeople($goals);
        $values = [];
        foreach ($people as $id => $user) {
            $values[$id] = [
                'amount'   => isset($goals[$id]) ? rtrim(rtrim($goals[$id]->getAmount(), '0'), '.') : '',
                'currency' => isset($goals[$id]) ? $goals[$id]->getCurrency() : $this->getDefaultCurrency($goals),
                'period'   => isset($goals[$id]) ? $goals[$id]->getPeriod() : 'month',
            ];
        }

        $errors = [];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
                $this->addFlashMessage('mautomic_crm.import.expired', [], FlashBag::LEVEL_ERROR);

                return $this->redirectToRoute('mautic_mautomic_crm_goal_index');
            }

            foreach ($request->request->all('goals') as $id => $goal) {
                if (!isset($people[$id]) || !is_array($goal)) {
                    continue;
                }

                $values[$id] = [
                    'amount'   => trim((string) ($goal['amount'] ?? '')),
                    'currency' => strtoupper(trim((string) ($goal['currency'] ?? ''))),
                    'period'   => (string) ($goal['period'] ?? ''),
                ];
                // "40 000", "40,000" and "40000,50"
                try {
                    $amount = 1 === preg_match('/^[\d.,\s]*$/u', $values[$id]['amount']) ? str_replace('.00', '', (string) ValueParser::amount($values[$id]['amount'])) : 'text';
                } catch (ImportException) {
                    $amount = 'text';
                }
                if (self::isValid(['amount' => $amount] + $values[$id])) {
                    $values[$id]['amount'] = $amount;
                } else {
                    $errors[] = $id;
                }
            }

            if ([] === $errors) {
                foreach ($values as $id => $value) {
                    $this->goals->save($people[$id], '' === $value['amount'] ? '0' : $value['amount'], $value['currency'], $value['period']);
                }
                $this->addFlashMessage('mautomic_crm.goal.saved');

                return $this->redirectToRoute('mautic_mautomic_crm_dashboard_index');
            }
        }

        return $this->delegateView([
            'viewParameters'  => ['people' => $people, 'values' => $values, 'errors' => $errors, 'periods' => array_keys(Goal::PERIODS)],
            'contentTemplate' => '@MautomicCrm/Goal/index.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautomic_crm_dashboard',
                'mauticContent' => 'mautomic_crm_goals',
                'route'         => $this->generateUrl('mautic_mautomic_crm_goal_index'),
            ],
        ]);
    }

    /**
     * @param array{amount: string, currency: string, period: string} $goal
     */
    private static function isValid(array $goal): bool
    {
        if ('' === $goal['amount']) {
            return true;
        }

        return 1 === preg_match('/^\d{1,13}(\.\d{1,2})?$/', $goal['amount'])
            && 1 === preg_match('/^[A-Z]{3}$/', $goal['currency'])
            && isset(Goal::PERIODS[$goal['period']]);
    }

    /**
     * @param array<int, Goal> $goals
     *
     * @return array<int, User> everybody who can log in, and those who still have a goal
     */
    private function getPeople(array $goals): array
    {
        $people = [];
        foreach ($this->users->findBy(['isPublished' => true]) as $user) {
            $people[(int) $user->getId()] = $user;
        }
        foreach ($goals as $id => $goal) {
            $people[$id] = $goal->getUser();
        }
        uasort($people, static fn (User $a, User $b): int => strnatcasecmp((string) $a->getName(), (string) $b->getName()));

        return $people;
    }

    /**
     * @param array<int, Goal> $goals
     */
    private function getDefaultCurrency(array $goals): string
    {
        $first = reset($goals);

        return false === $first ? (string) array_key_first($this->forecastModel->getCurrencies()) : $first->getCurrency();
    }
}
