<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Service\FlashBag;
use MauticPlugin\MautomicCrmBundle\Entity\AccessKey;
use MauticPlugin\MautomicCrmBundle\Entity\AccessKeyRepository;
use MauticPlugin\MautomicCrmBundle\Helper\AccessKeys;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Personal keys for assistants, and how to connect one. Administrators see the keys of everybody.
 */
class AssistantController extends CommonController
{
    public const CSRF_TOKEN_ID = 'mautomic_crm_assistant';

    private CrmSettings $settings;

    private AccessKeys $keys;

    private AccessKeyRepository $keyRepository;

    private RecordVisibility $visibility;

    #[Required]
    public function autowireAssistantController(CrmSettings $settings, AccessKeys $keys, AccessKeyRepository $keyRepository, RecordVisibility $visibility): void
    {
        $this->settings      = $settings;
        $this->keys          = $keys;
        $this->keyRepository = $keyRepository;
        $this->visibility    = $visibility;
    }

    public function indexAction(Request $request): Response
    {
        $this->checkAccess();

        $newKey = null;
        $name   = trim((string) $request->request->get('name'));
        if ($request->isMethod('POST') && $this->settings->isAssistantOn() && $this->hasValidToken($request)) {
            $days = $request->request->getInt('days');
            if ('' === $name || mb_strlen($name) > 100 || !in_array($days, AccessKeys::LIFETIMES, true)) {
                $this->addFlashMessage('mautomic_crm.assistant.key.invalid', [], FlashBag::LEVEL_ERROR);
            } else {
                $newKey = $this->keys->create($this->user, $name, $days);
                $name   = '';
            }
        }

        $address  = $this->generateUrl('mautic_mautomic_crm_mcp', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $response = $this->delegateView([
            'viewParameters' => [
                'isOn'        => $this->settings->isAssistantOn(),
                'canTurnOn'   => $this->security->isGranted('mautomic_crm:settings:edit'),
                'newKey'      => $newKey,
                'name'        => $name,
                'lifetimes'   => AccessKeys::LIFETIMES,
                'address'     => $address,
                'isSecure'    => str_starts_with($address, 'https://'),
                'accessKeys'  => $this->keyRepository->findForPage($this->security->isAdmin() ? null : (int) $this->user->getId()),
            ],
            'contentTemplate' => '@MautomicCrm/Assistant/index.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautomic_crm_dashboard',
                'mauticContent' => 'mautomic_crm_assistant',
                'route'         => $this->generateUrl('mautic_mautomic_crm_assistant'),
            ],
        ]);
        // The page can have a key on it
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function deleteAction(Request $request, int $keyId): Response
    {
        $this->checkAccess();

        $key = $this->keyRepository->find($keyId);
        if (!$key instanceof AccessKey || !$this->security->isAdmin() && $key->getUser()->getId() !== $this->user->getId()) {
            throw $this->createNotFoundException();
        }

        if ($this->hasValidToken($request)) {
            $this->keyRepository->deleteEntity($key);
            $this->addFlashMessage('mautomic_crm.assistant.key.deleted', ['%name%' => $key->getName()]);
        }

        return $this->redirectToRoute('mautic_mautomic_crm_assistant');
    }

    private function checkAccess(): void
    {
        if (!$this->visibility->canView('deals') && !$this->visibility->canView('tasks') && !$this->visibility->canView('notes')) {
            $this->throwAccessDenied();
        }
    }

    private function hasValidToken(Request $request): bool
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
            return true;
        }
        $this->addFlashMessage('mautomic_crm.import.expired', [], FlashBag::LEVEL_ERROR);

        return false;
    }
}
