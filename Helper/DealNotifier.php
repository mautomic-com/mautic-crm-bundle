<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells people in Mautic that a campaign has given them deals.
 */
class DealNotifier
{
    public function __construct(
        private readonly NotificationModel $notifications,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $router,
    ) {
    }

    /**
     * One notification, however many deals there are: a campaign can create hundreds at once.
     *
     * @param non-empty-list<Deal> $deals
     */
    public function notifyOwner(User $owner, array $deals, string $campaign): void
    {
        $locale = $owner->getLocale() ?: null;
        $count  = \count($deals);
        $link   = 1 === $count
            ? $this->router->generate('mautic_mautomic_crm_deal_action', ['objectAction' => 'view', 'objectId' => $deals[0]->getId()], UrlGeneratorInterface::ABSOLUTE_URL)
            : $this->router->generate('mautic_mautomic_crm_deal_index', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $this->notifications->addNotification(
            sprintf(
                '%s <a href="%s">%s</a>',
                htmlspecialchars($this->translator->trans('mautomic_crm.deal.assigned', ['%campaign%' => $campaign], null, $locale)),
                $link,
                htmlspecialchars($this->translator->trans('mautomic_crm.deal.assigned.open', ['%count%' => $count], null, $locale))
            ),
            'mautomic_crm',
            false,
            htmlspecialchars(1 === $count ? (string) $deals[0]->getName() : $this->translator->trans('mautomic_crm.deal.assigned.many', ['%count%' => $count], null, $locale)),
            'ri-briefcase-line',
            null,
            $owner,
        );
    }
}
