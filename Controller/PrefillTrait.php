<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\LeadBundle\Controller\CompanyController;
use Mautic\LeadBundle\Controller\LeadController;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Lets "new" forms start from a contact or company page: ?contactId=123 or ?companyId=123 selects that record
 * and leads back to its page.
 */
trait PrefillTrait
{
    private LeadModel $contactModel;

    private CompanyModel $companyModel;

    #[Required]
    public function autowirePrefill(LeadModel $contactModel, CompanyModel $companyModel): void
    {
        $this->contactModel = $contactModel;
        $this->companyModel = $companyModel;
    }

    /**
     * The contact or company from the query string, if the user is allowed to see it.
     */
    private function getOrigin(): Lead|Company|null
    {
        $query     = $this->getCurrentRequest()->query;
        $contactId = (int) $query->get('contactId', '0');
        $companyId = (int) $query->get('companyId', '0');

        $origin = match (true) {
            $contactId > 0 => $this->contactModel->getEntity($contactId),
            $companyId > 0 => $this->companyModel->getEntity($companyId),
            default        => null,
        };

        // Mautic guards companies with the contact permissions, too.
        if (null === $origin || !$this->security->hasEntityAccess('lead:leads:viewown', 'lead:leads:viewother', $origin->getPermissionUser())) {
            return null;
        }

        return $origin;
    }

    /**
     * @return array<string, int>
     */
    private function getOriginParameters(Lead|Company|null $origin): array
    {
        return null === $origin ? [] : [$origin instanceof Lead ? 'contactId' : 'companyId' => (int) $origin->getId()];
    }

    private function getOriginUrl(Lead|Company $origin): string
    {
        return $this->generateUrl(
            $origin instanceof Lead ? 'mautic_contact_action' : 'mautic_company_action',
            ['objectAction' => 'view', 'objectId' => $origin->getId()]
        );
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
            $this->prefill($entity, $this->getOrigin());
        }

        return $entity;
    }

    private function prefill(Deal|Task|Note $entity, Lead|Company|null $origin): void
    {
        if ($origin instanceof Lead) {
            $entity->setContact($origin);
        } elseif ($origin instanceof Company && $entity instanceof Deal) {
            $entity->setCompany($origin);
        }
    }

    /**
     * @param mixed $action
     */
    protected function getFormView(FormInterface $form, $action): FormView
    {
        $view   = parent::getFormView($form, $action);
        $origin = 'new' === $action ? $this->getOrigin() : null;

        if (null !== $origin) {
            $view->vars['action'] .= '?'.http_build_query($this->getOriginParameters($origin));
        }

        return $view;
    }

    /**
     * Keeps the contact or company in the browser's address, so reloading the form does not lose it.
     *
     * @param array<string, mixed> $args
     * @param mixed                $action
     *
     * @return array<string, mixed>
     */
    private function keepOriginInRoute(array $args, $action): array
    {
        $origin = 'new' === $action ? $this->getOrigin() : null;

        if (null !== $origin) {
            $args['passthroughVars']['route'] = $this->generateUrl($this->getActionRoute(), ['objectAction' => 'new'] + $this->getOriginParameters($origin));
        }

        return $args;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function redirectArgumentsToOrigin(array $args, Lead|Company $origin): array
    {
        return array_merge($args, [
            'returnUrl'       => $this->getOriginUrl($origin),
            'viewParameters'  => ['objectAction' => 'view', 'objectId' => $origin->getId()],
            'contentTemplate' => ($origin instanceof Lead ? LeadController::class : CompanyController::class).'::viewAction',
            'passthroughVars' => ['mauticContent' => $origin instanceof Lead ? 'lead' : 'company'],
        ]);
    }
}
