<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomContentEvent;
use Mautic\LeadBundle\Entity\Company;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Adds the Deals tab to Mautic's company page. Mautic 7.2 has no tabs there, so it shows from Mautic 7.3 on.
 */
final class CompanyTabSubscriber implements EventSubscriberInterface
{
    private const COMPANY_PAGE = '@MauticLead/Company/company.html.twig';

    public function __construct(
        private readonly RecordVisibility $visibility,
        private readonly DealRepository $dealRepository,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CoreEvents::VIEW_INJECT_CUSTOM_CONTENT => ['onCompanyPage', 0],
        ];
    }

    public function onCompanyPage(CustomContentEvent $event): void
    {
        $isTab     = $event->checkContext(self::COMPANY_PAGE, 'company.tabs');
        $isContent = $event->checkContext(self::COMPANY_PAGE, 'company.tabs.content');
        $company   = $event->getVars()['company'] ?? null;

        if ((!$isTab && !$isContent) || !$company instanceof Company || !$this->visibility->canView('deals')) {
            return;
        }

        $companyId = (int) $company->getId();
        $createdBy = $this->visibility->onlyCreatedBy('deals');

        if ($isTab) {
            $event->addTemplate('@MautomicCrm/Company/tab.html.twig', [
                'crmOpenDeals' => $this->dealRepository->countOpenDealsForCompany($companyId, $createdBy),
            ]);

            return;
        }

        $deals = ['open' => [], 'won' => [], 'lost' => []];
        foreach ($this->dealRepository->findForCompanyPage($companyId, $createdBy) as $deal) {
            $deals[$deal->getStage()?->getType() ?? 'open'][] = $deal;
        }

        $event->addTemplate('@MautomicCrm/Company/tab_content.html.twig', [
            'crm' => [
                'companyId'     => $companyId,
                'openDeals'     => $deals['open'],
                'closedDeals'   => array_merge($deals['won'], $deals['lost']),
                'summary'       => [
                    'open' => ['count' => count($deals['open']), 'totals' => $this->totalsByCurrency($deals['open'])],
                    'won'  => ['count' => count($deals['won']), 'totals' => $this->totalsByCurrency($deals['won'])],
                ],
                'canCreateDeal' => $this->visibility->canCreate('deals'),
            ],
        ]);
    }

    /**
     * Amounts in different currencies are never added together.
     *
     * @param Deal[] $deals
     *
     * @return array<string, float> currency => total, the largest first
     */
    private function totalsByCurrency(array $deals): array
    {
        $totals = [];
        foreach ($deals as $deal) {
            if (null !== $deal->getAmount()) {
                $currency          = (string) $deal->getCurrency();
                $totals[$currency] = ($totals[$currency] ?? 0.0) + (float) $deal->getAmount();
            }
        }
        arsort($totals);

        return $totals;
    }
}
