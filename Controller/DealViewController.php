<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Service\FlashBag;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldRepository;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealViewType;
use MauticPlugin\MautomicCrmBundle\Helper\DealFilters;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\DealViewModel;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Saves and deletes views of the deal list.
 */
class DealViewController extends CommonController
{
    private DealViewModel $dealViewModel;

    private DealFieldRepository $dealFieldRepository;

    private RecordVisibility $recordVisibility;

    #[Required]
    public function autowireDealViewController(
        DealViewModel $dealViewModel,
        DealFieldRepository $dealFieldRepository,
        RecordVisibility $recordVisibility,
    ): void {
        $this->dealViewModel       = $dealViewModel;
        $this->dealFieldRepository = $dealFieldRepository;
        $this->recordVisibility    = $recordVisibility;
    }

    public function saveAction(Request $request): RedirectResponse
    {
        $this->denyUnlessCanViewDeals();

        $filters = DealFilters::fromQuery($request->query->all(), $this->dealFieldRepository->getPublishedTypes());
        $query   = $filters->toQuery();
        $form    = $this->createForm(DealViewType::class);
        $form->handleRequest($request);

        if ([] === $query || !$form->isSubmitted() || !$form->isValid()) {
            $this->addFlashMessage('mautomic_crm.deal.view.invalid', [], FlashBag::LEVEL_ERROR);

            return $this->redirectToRoute('mautic_mautomic_crm_deal_index', $query);
        }

        $data = $form->getData();
        $view = $this->dealViewModel->saveFilters($this->user, $data['name'], $filters, $data['shared']);
        $this->addFlashMessage('mautomic_crm.deal.view.saved', ['%name%' => $view->getName()]);

        return $this->redirectToRoute('mautic_mautomic_crm_deal_index', $query + ['view' => $view->getId(), 'search' => '']);
    }

    public function deleteAction(Request $request, int $viewId): RedirectResponse
    {
        $this->denyUnlessCanViewDeals();

        // Mautic checks the CSRF token of AJAX requests only
        if (!$request->isXmlHttpRequest()) {
            $this->throwAccessDenied();
        }

        $view = $this->dealViewModel->getEntity($viewId);
        if (null !== $view) {
            if (!$this->dealViewModel->canDelete($view, $this->user)) {
                $this->throwAccessDenied();
            }

            $this->dealViewModel->deleteEntity($view);
            $this->addFlashMessage('mautomic_crm.deal.view.deleted', ['%name%' => $view->getName()]);
        }

        return $this->redirectToRoute('mautic_mautomic_crm_deal_index');
    }

    private function denyUnlessCanViewDeals(): void
    {
        if (!$this->recordVisibility->canView('deals')) {
            $this->throwAccessDenied();
        }
    }
}
