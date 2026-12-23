<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;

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
    public function canOpen(string $group, ?int $createdBy): bool
    {
        return $this->security->hasEntityAccess("mautomic_crm:{$group}:viewown", "mautomic_crm:{$group}:viewother", (int) $createdBy);
    }

    public function canCreate(string $group): bool
    {
        return (bool) $this->security->isGranted("mautomic_crm:{$group}:create");
    }

    /**
     * Without "view other" a user sees only the records they created.
     *
     * @return int|null the user's id, or null when there is no such limit
     */
    public function onlyCreatedBy(string $group): ?int
    {
        return $this->security->isGranted("mautomic_crm:{$group}:viewother") ? null : (int) $this->userHelper->getUser()?->getId();
    }
}
