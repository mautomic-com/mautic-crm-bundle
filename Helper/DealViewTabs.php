<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Model\DealViewModel;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The tabs above the deal list: all deals, the views everyone has from the start, and the saved ones.
 */
final class DealViewTabs
{
    private const DEFAULTS = [
        'all'                => [],
        'my_open'            => ['status' => 'open', 'owner' => DealFilters::ME],
        'closing_this_month' => ['status' => 'open', 'close' => 'this_month'],
        'overdue'            => ['status' => 'open', 'close' => 'past'],
    ];

    public function __construct(
        private readonly DealViewModel $dealViewModel,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * A tab is active when the list has exactly its filters. The view in the address only decides between views with
     * the same filters.
     *
     * @param array<array-key, string> $fieldTypes custom fields: alias => type
     *
     * @return list<array{id: ?int, name: string, query: array<string, mixed>, sharedBy: ?string, canDelete: bool, active: bool}>
     */
    public function getTabs(User $user, DealFilters $current, array $fieldTypes, int $viewId): array
    {
        $tabs = [];
        foreach (self::DEFAULTS as $key => $query) {
            $tabs[] = [
                'id'        => null,
                'name'      => $this->translator->trans('mautomic_crm.deal.view.'.$key),
                'query'     => $query,
                'sharedBy'  => null,
                'canDelete' => false,
                'active'    => false,
            ];
        }

        foreach ($this->dealViewModel->getRepository()->findForUser((int) $user->getId()) as $view) {
            $tabs[] = [
                'id'        => $view->getId(),
                'name'      => (string) $view->getName(),
                'query'     => DealFilters::fromQuery($view->getFilters(), $fieldTypes)->toQuery(),
                'sharedBy'  => $view->getIsShared() ? (string) $view->getCreatedByUser() : null,
                'canDelete' => $this->dealViewModel->canDelete($view, $user),
                'active'    => false,
            ];
        }

        $matching = array_filter($tabs, static fn (array $tab): bool => $tab['query'] == $current->toQuery());
        $chosen   = array_filter($matching, static fn (array $tab): bool => $viewId === $tab['id']);
        $active   = array_key_first($chosen) ?? array_key_first($matching);
        if (null !== $active) {
            $tabs[$active]['active'] = true;
        }

        return $tabs;
    }
}
