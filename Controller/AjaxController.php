<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\AjaxController as CommonAjaxController;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Form\RecordChoices;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Answers Mautic's selects that search while somebody types, see RecordType.
 */
class AjaxController extends CommonAjaxController
{
    private RecordChoices $choices;

    #[Required]
    public function autowireMautomicCrmAjaxController(RecordChoices $choices): void
    {
        $this->choices = $choices;
    }

    public function findContactsAction(Request $request): JsonResponse
    {
        return $this->find(Lead::class, $request);
    }

    public function findCompaniesAction(Request $request): JsonResponse
    {
        return $this->find(Company::class, $request);
    }

    public function findDealsAction(Request $request): JsonResponse
    {
        return $this->find(Deal::class, $request);
    }

    /**
     * @param class-string $class
     */
    private function find(string $class, Request $request): JsonResponse
    {
        return new JsonResponse($this->choices->find($class, mb_substr((string) $request->query->get('text'), 0, 100)));
    }
}
