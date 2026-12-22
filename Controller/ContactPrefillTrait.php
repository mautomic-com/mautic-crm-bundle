<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\LeadBundle\Controller\LeadController;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Lets "new" forms start from a contact: ?contactId=123 selects the contact and leads back to its page.
 */
trait ContactPrefillTrait
{
    private LeadModel $contactModel;

    #[Required]
    public function autowireContactPrefill(LeadModel $contactModel): void
    {
        $this->contactModel = $contactModel;
    }

    /**
     * The contact from the query string, if the user is allowed to see it.
     */
    private function getRequestedContact(): ?Lead
    {
        $contactId = (int) $this->getCurrentRequest()->query->get('contactId', '0');
        $contact   = $contactId > 0 ? $this->contactModel->getEntity($contactId) : null;

        if (!$contact instanceof Lead || !$this->security->hasEntityAccess('lead:leads:viewown', 'lead:leads:viewother', $contact->getPermissionUser())) {
            return null;
        }

        return $contact;
    }

    private function getContactUrl(Lead $contact): string
    {
        return $this->generateUrl('mautic_contact_action', ['objectAction' => 'view', 'objectId' => $contact->getId()]);
    }

    /**
     * @param mixed $action
     * @param mixed $objectId
     * @param mixed $isClone
     *
     * @return mixed
     */
    protected function getFormEntity($action, &$objectId = null, &$isClone = false)
    {
        $entity = parent::getFormEntity($action, $objectId, $isClone);

        if ('new' === $action && ($entity instanceof Deal || $entity instanceof Task || $entity instanceof Note)) {
            $contact = $this->getRequestedContact();
            if (null !== $contact) {
                $entity->setContact($contact);
            }
        }

        return $entity;
    }

    /**
     * @param mixed $action
     */
    protected function getFormView(FormInterface $form, $action): FormView
    {
        $view    = parent::getFormView($form, $action);
        $contact = 'new' === $action ? $this->getRequestedContact() : null;

        if (null !== $contact) {
            $view->vars['action'] .= '?contactId='.$contact->getId();
        }

        return $view;
    }

    /**
     * Keeps ?contactId= in the browser's address, so reloading the form does not lose the contact.
     *
     * @param array<string, mixed> $args
     * @param mixed                $action
     *
     * @return array<string, mixed>
     */
    private function keepContactInRoute(array $args, $action): array
    {
        $contact = 'new' === $action ? $this->getRequestedContact() : null;

        if (null !== $contact) {
            $args['passthroughVars']['route'] = $this->generateUrl($this->getActionRoute(), ['objectAction' => 'new', 'contactId' => $contact->getId()]);
        }

        return $args;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function redirectArgumentsToContact(array $args, Lead $contact): array
    {
        return array_merge($args, [
            'returnUrl'       => $this->getContactUrl($contact),
            'viewParameters'  => ['objectAction' => 'view', 'objectId' => $contact->getId()],
            'contentTemplate' => LeadController::class.'::viewAction',
            'passthroughVars' => ['mauticContent' => 'lead'],
        ]);
    }
}
