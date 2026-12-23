<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Model\ForecastModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class DashboardController extends CommonController
{
    private ForecastModel $forecastModel;

    private PipelineRepository $pipelineRepository;

    #[Required]
    public function autowireDashboardController(
        ForecastModel $forecastModel,
        PipelineRepository $pipelineRepository,
    ): void {
        $this->forecastModel = $forecastModel;
        $this->pipelineRepository = $pipelineRepository;
    }

    public function indexAction(Request $request): Response
    {
        if (!$this->security->isGranted('mautomic_crm:deals:view')) {
            $this->throwAccessDenied();
        }

        $pipelineId = $request->query->getInt('pipeline', 0) ?: null;

        $pipelines = $this->pipelineRepository
            ->createQueryBuilder('p')
            ->where('p.isPublished = :published')
            ->setParameter('published', true)
            ->orderBy('p.name', 'ASC')
            ->getQuery()
            ->getResult();

        $kpis           = $this->forecastModel->getKpis($pipelineId);
        $funnelData     = $this->forecastModel->getFunnelData($pipelineId);
        $revenueData    = $this->forecastModel->getRevenueOverTime($pipelineId);
        $dealsByStage   = $this->forecastModel->getDealsByStage($pipelineId);
        $atRiskDeals    = $this->forecastModel->getAtRiskDeals($pipelineId);
        $topDeals       = $this->forecastModel->getTopDeals($pipelineId);
        $recentActivity = $this->forecastModel->getRecentActivity($pipelineId);
        $lostReasons    = $this->forecastModel->getLostReasons($pipelineId);

        return $this->delegateView([
            'viewParameters' => [
                'kpis'           => $kpis,
                'funnelData'     => $funnelData,
                'revenueData'    => $revenueData,
                'dealsByStage'   => $dealsByStage,
                'atRiskDeals'    => $atRiskDeals,
                'topDeals'       => $topDeals,
                'recentActivity' => $recentActivity,
                'lostReasons'    => $lostReasons,
                'pipelines'      => $pipelines,
                'pipelineId'     => $pipelineId,
            ],
            'contentTemplate' => '@MautomicCrm/Dashboard/index.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautomic_crm_dashboard',
                'mauticContent' => 'mautomicCrmDashboard',
                'route'         => $this->generateUrl('mautic_mautomic_crm_dashboard_index'),
            ],
        ]);
    }
}
