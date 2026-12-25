<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use MauticPlugin\MautomicCrmBundle\Form\Type\SettingsType;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class SettingsController extends CommonController
{
    private CrmSettings $settings;

    #[Required]
    public function autowireSettingsController(CrmSettings $settings): void
    {
        $this->settings = $settings;
    }

    public function indexAction(Request $request): Response
    {
        if (!$this->security->isGranted('mautomic_crm:settings:edit')) {
            $this->throwAccessDenied();
        }

        $form = $this->createForm(SettingsType::class, $this->settings->all(), [
            'action' => $this->generateUrl('mautic_mautomic_crm_settings_index'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->settings->save($form->getData());
            $this->addFlashMessage('mautomic_crm.settings.saved');

            return $this->redirectToRoute('mautic_mautomic_crm_settings_index');
        }

        return $this->delegateView([
            'viewParameters'  => ['form' => $form->createView()],
            'contentTemplate' => '@MautomicCrm/Settings/general.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautomic_crm_settings',
                'mauticContent' => 'mautomic_crm_settings',
                'route'         => $this->generateUrl('mautic_mautomic_crm_settings_index'),
            ],
        ]);
    }
}
