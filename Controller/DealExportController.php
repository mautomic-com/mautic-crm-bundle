<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Helper\DealExport;
use MauticPlugin\MautomicCrmBundle\Helper\DealFilters;
use MauticPlugin\MautomicCrmBundle\Helper\DealViewTabs;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * The deal list as a file. The address has the same filters as the list.
 */
class DealExportController extends CommonController
{
    private const LIST_SESSION = 'mautic.mautomic_crm.deal.';

    private DealExport $export;

    private DealRepository $deals;

    private DealFieldRepository $dealFields;

    private DealViewTabs $viewTabs;

    private RecordVisibility $visibility;

    #[Required]
    public function autowireDealExportController(
        DealExport $export,
        DealRepository $deals,
        DealFieldRepository $dealFields,
        DealViewTabs $viewTabs,
        RecordVisibility $visibility,
    ): void {
        $this->export = $export;
        $this->deals = $deals;
        $this->dealFields = $dealFields;
        $this->viewTabs = $viewTabs;
        $this->visibility = $visibility;
    }

    public function indexAction(Request $request): Response
    {
        $this->checkAccess();

        $filters = $this->getFilters($request);
        $search  = $this->getSearch($request);
        $viewId  = $request->query->getInt('view');
        $views   = [];
        foreach ($this->viewTabs->getTabs($this->user, $filters, $this->dealFields->getPublishedTypes(), $viewId) as $tab) {
            $views[] = [
                'name'   => $tab['name'],
                'query'  => $tab['query'] + ['search' => ''] + (null === $tab['id'] ? [] : ['view' => $tab['id']]),
                'active' => $tab['active'] && '' === $search,
            ];
        }

        $query = $filters->toQuery() + ['search' => $search];
        if (!in_array(true, array_column($views, 'active'), true)) {
            array_unshift($views, ['name' => $this->translator->trans('mautomic_crm.export.current_list'), 'query' => $query, 'active' => true]);
        }

        return $this->delegateView([
            'viewParameters' => [
                'views'    => $views,
                'query'    => $query,
                'count'    => count($this->getDealIds($request)),
                'choices'  => $this->export->getChoices(),
            ],
            'contentTemplate' => '@MautomicCrm/Deal/export.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_mautomic_crm_deal_index',
                'mauticContent' => 'mautomic_crm_deal_export',
                'route'         => $this->generateUrl('mautic_mautomic_crm_deal_export', $query),
            ],
        ]);
    }

    public function downloadAction(Request $request): Response
    {
        $this->checkAccess();

        $dealIds   = $this->getDealIds($request);
        $columns   = array_filter($request->request->all('columns'), is_string(...));
        $semicolon = 'semicolon' === $request->request->get('separator');

        $response = new StreamedResponse(function () use ($dealIds, $columns, $semicolon): void {
            $output = fopen('php://output', 'w');
            if (false === $output) {
                throw new \RuntimeException('The file cannot be written.');
            }
            $this->export->write($output, $dealIds, $columns, $semicolon);
            fclose($output);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'deals-'.date('Y-m-d').'.csv'));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function checkAccess(): void
    {
        if (!$this->visibility->canView('deals') || !$this->security->isGranted('mautomic_crm:export:enable')) {
            $this->throwAccessDenied();
        }
    }

    private function getFilters(Request $request): DealFilters
    {
        return DealFilters::fromQuery($request->query->all(), $this->dealFields->getPublishedTypes());
    }

    /**
     * The search isn't in the address of the list: Mautic keeps it in the session.
     */
    private function getSearch(Request $request): string
    {
        $search = $request->query->all()['search'] ?? $request->getSession()->get(self::LIST_SESSION.'filter', '');

        return is_string($search) ? $search : '';
    }

    /**
     * @return int[] deals that are on the list, in its order
     */
    private function getDealIds(Request $request): array
    {
        $session = $request->getSession();

        return $this->deals->getListIds([
            'dealFilters' => $this->getFilters($request)->forUser((int) $this->user->getId()),
            'filter'      => ['string' => $this->getSearch($request), 'force' => []],
            'orderBy'     => $session->get(self::LIST_SESSION.'orderby', 'd.name'),
            'orderByDir'  => $session->get(self::LIST_SESSION.'orderbydir', 'ASC'),
        ], $this->visibility->onlyOf('deals'));
    }
}
