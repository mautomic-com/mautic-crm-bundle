<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskQueue;

/**
 * Which CRM records the current user may see on Mautic's own pages: the same rule as on the CRM lists.
 */
final class RecordVisibility
{
    public function __construct(
        private readonly CorePermissions $security,
        private readonly UserHelper $userHelper,
    ) {
    }

    /**
     * @param string $group permission group: deals, tasks or notes
     */
    public function canView(string $group): bool
    {
        return (bool) $this->security->isGranted(
            ["mautomic_crm:{$group}:viewown", "mautomic_crm:{$group}:viewother"],
            'MATCH_ONE'
        );
    }

    public function canEdit(string $group): bool
    {
        return (bool) $this->security->isGranted(
            ["mautomic_crm:{$group}:editown", "mautomic_crm:{$group}:editother"],
            'MATCH_ONE'
        );
    }

    /**
     * Whether the user may open the page of this record.
     */
    public function canOpen(string $group, Deal|Note|Task|TaskQueue $record): bool
    {
        return $this->hasAccess('view', $group, $record);
    }

    public function canChange(string $group, Deal|Note|Task|TaskQueue $record): bool
    {
        return $this->hasAccess('edit', $group, $record);
    }

    public function canDelete(string $group, Deal|Note|Task|TaskQueue $record): bool
    {
        return $this->hasAccess('delete', $group, $record);
    }

    private function hasAccess(string $action, string $group, Deal|Note|Task|TaskQueue $record): bool
    {
        return $this->isAllowed($action, $group, (int) ($record instanceof Note ? $record->getCreatedBy() : $record->getPermissionUser()));
    }

    /**
     * @param string $action view, edit or delete
     * @param int    $userId whose record it is, see getPermissionUser() of the entity
     */
    public function isAllowed(string $action, string $group, int $userId): bool
    {
        return $this->security->hasEntityAccess("mautomic_crm:{$group}:{$action}own", "mautomic_crm:{$group}:{$action}other", $userId);
    }

    public function canCreate(string $group): bool
    {
        return (bool) $this->security->isGranted("mautomic_crm:{$group}:create");
    }

    /**
     * Without "view other" a user sees only their own records: those they own, or created when nobody owns them.
     * A note has no owner, so it belongs to its author.
     *
     * @return int|null the user's id, or null when there is no such limit
     */
    public function onlyOf(string $group): ?int
    {
        return $this->security->isGranted("mautomic_crm:{$group}:viewother") ? null : (int) $this->userHelper->getUser()?->getId();
    }
}
