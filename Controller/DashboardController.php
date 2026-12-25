<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\ForecastModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class DashboardController extends CommonController
{
    private ForecastModel $forecastModel;

    private PipelineRepository $pipelineRepository;

    private RecordVisibility $visibility;

    #[Required]
    public function autowireDashboardController(
        ForecastModel $forecastModel,
        PipelineRepository $pipelineRepository,
        RecordVisibility $visibility,
    ): void {
        $this->forecastModel = $forecastModel;
        $this->pipelineRepository = $pipelineRepository;
        $this->visibility = $visibility;
    }

    public function indexAction(Request $request): Response
    {
        if (!$this->visibility->canView('deals')) {
            $this->throwAccessDenied();
        }

        $pipelineId = $request->query->getInt('pipeline') ?: null;
        $currencies = $this->forecastModel->getCurrencies($pipelineId);
        $currency   = $this->forecastModel->chooseCurrency($currencies, $request->query->get('currency'));

        return $this->delegateView([
            'viewParameters' => [
                'kpis'           => $this->forecastModel->getKpis($pipelineId, $currency),
                'openStages'     => $this->getOpenStages($pipelineId, $currency),
                'revenue'        => $this->forecastModel->getRevenueOverTime($pipelineId, $currency),
                'atRiskDeals'    => $this->forecastModel->getAtRiskDeals($pipelineId, $currency),
                'topDeals'       => $this->forecastModel->getTopDeals($pipelineId, $currency),
                'recentDeals'    => $this->forecastModel->getRecentDeals($pipelineId, $currency),
                'sources'        => $this->forecastModel->getWonBySource($pipelineId, $currency),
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
