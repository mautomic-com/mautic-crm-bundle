<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\LeadBundle\DataObject\LeadManipulator;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealNewPersonType;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealPersonType;
use MauticPlugin\MautomicCrmBundle\Helper\PersonLookup;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\JsonResponse;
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

    private LeadModel $contactModel;

    private PersonLookup $personLookup;

    #[Required]
    public function autowireDealPersonController(DealModel $dealModel, LeadModel $contactModel, PersonLookup $personLookup): void
    {
        $this->dealModel    = $dealModel;
        $this->contactModel = $contactModel;
        $this->personLookup = $personLookup;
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

    /**
     * What adding this email address to the deal would do. Changes nothing.
     */
    public function lookupAction(Request $request, int $dealId): JsonResponse
    {
        $deal = $this->getEditableDeal($dealId);
        $this->denyUnlessCanCreateContacts();

        return $this->describe(...$this->personLookup->find($deal, trim((string) $request->request->get('email'))));
    }

    /**
     * Adds a person by email and creates the contact when nobody has this address.
     */
    public function newAction(Request $request, int $dealId): JsonResponse
    {
        $deal = $this->getEditableDeal($dealId);
        $this->denyUnlessCanCreateContacts();

        $form = $this->createForm(DealNewPersonType::class);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            $error = $form->getErrors(true)->current();

            return new JsonResponse([
                'status'  => 'form',
                'message' => $error instanceof FormError ? $error->getMessage() : $this->translator->trans('mautomic_crm.deal.person.new.error'),
            ]);
        }

        $data               = $form->getData();
        [$status, $contact] = $this->personLookup->find($deal, $data['email']);
        if (PersonLookup::NEW === $status) {
            $contact = $this->createContact($data);
        } elseif (PersonLookup::EXISTING !== $status || null === $contact) {
            return $this->describe($status, $contact);
        }

        $this->dealModel->addPerson($deal, $contact, $data['role']);
        $this->addFlashMessage('mautomic_crm.deal.person.added');

        return new JsonResponse(['status' => 'added']);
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

    private function describe(string $status, ?Lead $contact): JsonResponse
    {
        $name = null === $contact ? '' : ($contact->getName() ?: $contact->getEmail());

        return new JsonResponse([
            'status'  => $status,
            'message' => $this->translator->trans('mautomic_crm.deal.person.lookup.'.$status, ['%name%' => $name]),
        ]);
    }

    /**
     * @param array{email: string, firstname: ?string, lastname: ?string, role: string} $data
     */
    private function createContact(array $data): Lead
    {
        // Like Mautic's own form for a new contact: the user owns it and is named in its history.
        $contact = new Lead();
        $contact->setOwner($this->user);
        $contact->setManipulator(new LeadManipulator('lead', 'lead', null, $this->user?->getName()));
        $this->contactModel->setFieldValues($contact, array_filter([
            'email'     => $data['email'],
            'firstname' => $data['firstname'],
            'lastname'  => $data['lastname'],
        ]), true, false);
        $this->contactModel->saveEntity($contact);

        return $contact;
    }

    private function denyUnlessCanCreateContacts(): void
    {
        if (!$this->security->isGranted('lead:leads:create')) {
            $this->throwAccessDenied();
        }
    }

    private function getEditableDeal(int $dealId): Deal
    {
        $deal = $this->dealModel->getEntity($dealId);
        if (null === $deal) {
            throw $this->createNotFoundException();
        }

        if (!$this->security->hasEntityAccess('mautomic_crm:deals:editown', 'mautomic_crm:deals:editother', $deal->getPermissionUser())) {
            $this->throwAccessDenied();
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
