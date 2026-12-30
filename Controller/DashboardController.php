<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Helper\SalesGoals;
use MauticPlugin\MautomicCrmBundle\Model\ForecastModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class DashboardController extends CommonController
{
    private ForecastModel $forecastModel;

    private PipelineRepository $pipelineRepository;

    private RecordVisibility $visibility;

    private SalesGoals $goals;

    private CrmSettings $settings;

    #[Required]
    public function autowireDashboardController(
        ForecastModel $forecastModel,
        PipelineRepository $pipelineRepository,
        RecordVisibility $visibility,
        SalesGoals $goals,
        CrmSettings $settings,
    ): void {
        $this->forecastModel      = $forecastModel;
        $this->pipelineRepository = $pipelineRepository;
        $this->visibility         = $visibility;
        $this->goals              = $goals;
        $this->settings           = $settings;
    }

    public function indexAction(Request $request): Response
    {
        if (!$this->visibility->canView('deals')) {
            $this->throwAccessDenied();
        }

        // "All pipelines" is empty, and getInt() refuses that
        $pipelineId = (int) $request->query->get('pipeline') ?: null;
        $currencies = $this->forecastModel->getCurrencies($pipelineId);
        $currency   = $this->forecastModel->chooseCurrency($currencies, $request->query->get('currency'));

        $goalsView  = $request->query->getString('goals');
        $goalsView  = in_array($goalsView, SalesGoals::VIEWS, true) ? $goalsView : 'month';

        return $this->delegateView([
            'viewParameters' => [
                'goals'          => $this->goals->getProgress($goalsView),
                'hasAssistant'   => $this->settings->isAssistantOn(),
                'goalsView'      => $goalsView,
                'canEditGoals'   => $this->security->isGranted('mautomic_crm:goals:enable'),
                'kpis'           => $this->forecastModel->getKpis($pipelineId, $currency),
                'openStages'     => $this->getOpenStages($pipelineId, $currency),
                'revenue'        => $this->forecastModel->getRevenueOverTime($pipelineId, $currency),
                'atRiskDeals'    => $this->forecastModel->getAtRiskDeals($pipelineId, $currency),
                'topDeals'       => $this->forecastModel->getTopDeals($pipelineId, $currency),
                'recentDeals'    => $this->forecastModel->getRecentDeals($pipelineId, $currency),
                'sources'        => $this->forecastModel->getWonBySource($pipelineId, $currency),
                'stageTimes'     => $this->forecastModel->getStageTimes($pipelineId, $currency),
                'stuckDeals'     => $this->forecastModel->countStuckDeals($pipelineId),
                'lostReasons'    => $this->forecastModel->getLostReasons($pipelineId, $currency),
                'pipelines'      => $this->pipelineRepository->findBy(['isPublished' => true], ['name' => 'ASC']),
                'pipelineId'     => $pipelineId,
                'currencies'     => $currencies,
                'currency'       => $currency,
                'isLimited'      => null !== $this->visibility->onlyOf('deals'),
            ],
            'contentTemplate' => '@MautomicCrm/Dashboard/index.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautomic_crm_dashboard',
                'mauticContent' => 'mautomicCrmDashboard',
                'route'         => $this->generateUrl('mautic_mautomic_crm_dashboard_index', $request->query->all()),
            ],
        ]);
    }

    /**
     * Stages with open deals, by the name of their pipeline.
     *
     * @return array<string, array<int, array{id: int, name: string, pipeline: string, type: string, probability: int, count: int, value: float}>>
     */
    private function getOpenStages(?int $pipelineId, string $currency): array
    {
        $stages = [];
        foreach ($this->forecastModel->getDealsByStage($pipelineId, $currency) as $stage) {
            if (Stage::TYPE_OPEN === $stage['type']) {
                $stages[$stage['pipeline']][] = $stage;
            }
        }

        return $stages;
    }
}
