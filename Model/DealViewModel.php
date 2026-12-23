<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Model;

use Mautic\CoreBundle\Model\FormModel;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\DealView;
use MauticPlugin\MautomicCrmBundle\Entity\DealViewRepository;
use MauticPlugin\MautomicCrmBundle\Helper\DealFilters;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends FormModel<DealView>
 */
class DealViewModel extends FormModel
{
    private DealViewRepository $dealViewRepository;

    #[Required]
    public function autowireDealViewModel(DealViewRepository $dealViewRepository): void
    {
        $this->dealViewRepository = $dealViewRepository;
    }

    public function getPermissionBase(): string
    {
        return 'mautomic_crm:deals';
    }

    public function getRepository(): DealViewRepository
    {
        return $this->dealViewRepository;
    }

    /**
     * Saves the filters under a name. A view of the same user with that name is replaced, which is how a view is changed.
     */
    public function saveFilters(User $user, string $name, DealFilters $filters, bool $isShared): DealView
    {
        $view = $this->dealViewRepository->findOneBy(['createdBy' => $user->getId(), 'name' => $name]) ?? new DealView();
        $view->setName($name);
        $view->setFilters($filters->toQuery());
        $view->setIsShared($isShared);
        $this->saveEntity($view);

        return $view;
    }

    public function canDelete(DealView $view, User $user): bool
    {
        return $user->isAdmin() || (int) $view->getCreatedBy() === (int) $user->getId();
    }

    protected function dispatchEvent($action, &$entity, $isNew = false, ?Event $event = null): ?Event
    {
        return null;
    }
}
