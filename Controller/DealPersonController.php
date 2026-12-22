<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealPersonType;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * The people on a deal: add, change the role, make primary, remove.
 */
class DealPersonController extends CommonController
{
    public const CSRF_TOKEN_ID = 'mautomic_crm_deal_person';

    private DealModel $dealModel;

    #[Required]
    public function autowireDealPersonController(DealModel $dealModel): void
    {
        $this->dealModel = $dealModel;
    }

    public function addAction(Request $request, int $dealId): RedirectResponse
    {
        $deal = $this->getEditableDeal($dealId);
        $form = $this->createForm(DealPersonType::class, null, ['deal' => $deal]);
        $form->handleRequest($request);
        $data = $form->getData();

        if (!$form->isSubmitted() || !$form->isValid() || !($data['contact'] ?? null) instanceof Lead) {
            return $this->backToDeal($deal, 'mautomic_crm.deal.person.add.invalid', FlashBag::LEVEL_ERROR);
        }

        $this->dealModel->addPerson($deal, $data['contact'], $data['role']);

        return $this->backToDeal($deal, 'mautomic_crm.deal.person.added');
    }

    public function updateAction(Request $request, int $dealId, int $personId): RedirectResponse
    {
        $deal = $this->getEditableDeal($dealId);
        $post = $request->request;
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $post->get('_token'))) {
            return $this->backToDeal($deal, 'mautomic_crm.deal.person.expired', FlashBag::LEVEL_ERROR);
        }

        $person = $this->findPerson($deal, $personId);
        if (null === $person) {
            return $this->backToDeal($deal, 'mautomic_crm.deal.person.notfound', FlashBag::LEVEL_ERROR);
        }

        if ('remove' === $post->get('task')) {
            $newPrimary = $this->findPerson($deal, (int) $post->get('newPrimary'));

            return $this->dealModel->removePerson($deal, $person, $newPrimary)
                ? $this->backToDeal($deal, 'mautomic_crm.deal.person.removed')
                : $this->backToDeal($deal, 'mautomic_crm.deal.person.choose_primary', FlashBag::LEVEL_ERROR);
        }

        $role = (string) $post->get('role');
        if ('' !== $role && !\in_array($role, DealContact::ROLES, true)) {
            return $this->backToDeal($deal, 'mautomic_crm.deal.person.role.invalid', FlashBag::LEVEL_ERROR);
        }

        $this->dealModel->updatePerson($deal, $person, '' !== $role ? $role : null, 'primary' === $post->get('task'));

        return $this->backToDeal($deal, 'mautomic_crm.deal.person.updated');
    }

    private function getEditableDeal(int $dealId): Deal
    {
        $deal = $this->dealModel->getEntity($dealId);
        if (null === $deal) {
            throw $this->createNotFoundException();
        }

        if (!$this->security->hasEntityAccess('mautomic_crm:deals:editown', 'mautomic_crm:deals:editother', $deal->getCreatedBy())) {
            $this->accessDenied();
        }

        return $deal;
    }

    private function findPerson(Deal $deal, int $personId): ?DealContact
    {
        foreach ($deal->getPeople() as $person) {
            if ($person->getId() === $personId) {
                return $person;
            }
        }

        return null;
    }

    private function backToDeal(Deal $deal, string $message, string $level = FlashBag::LEVEL_NOTICE): RedirectResponse
    {
        $this->addFlashMessage($message, [], $level);

        return $this->redirectToRoute('mautic_mautomic_crm_deal_action', ['objectAction' => 'view', 'objectId' => $deal->getId()]);
    }
}
