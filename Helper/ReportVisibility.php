<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\ReportBundle\Entity\Report;
use Mautic\UserBundle\Entity\PermissionRepository;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;

/**
 * Whose deals a report may show. Mautic checks only who may open the report, not what is in it.
 *
 * A report sent on a schedule is made by a cron job, where nobody is logged in. It has the deals which both its owner and
 * the person who saved it last may see: everybody who may edit a report can choose another owner, or send the report of
 * somebody else to their own address.
 */
final class ReportVisibility
{
    public const NOBODY = 0;

    public function __construct(
        private readonly RecordVisibility $visibility,
        private readonly UserHelper $userHelper,
        private readonly CorePermissions $security,
        private readonly UserRepository $userRepository,
        private readonly PermissionRepository $permissionRepository,
    ) {
    }

    /**
     * @return int|null only the deals of the user with this ID, NOBODY for no deals at all, or null for all deals
     */
    public function getDealsOf(Report $report): ?int
    {
        if (null === $this->userHelper->getUser(true)) {
            return $this->getDealsWithoutReader((int) $report->getCreatedBy(), (int) $report->getModifiedBy());
        }

        return $this->visibility->canView('deals') ? $this->visibility->onlyOf('deals') : self::NOBODY;
    }

    private function getDealsWithoutReader(int $ownerId, int $editorId): ?int
    {
        $owner = $ownerId > 0 ? $this->userRepository->find($ownerId) : null;
        // Somebody who can't sign in any more can't see deals either
        if (!$owner instanceof User || !$owner->isPublished()) {
            return self::NOBODY;
        }

        $dealsOfOwner = $this->getDealsOfUser($owner);
        if (0 === $editorId || $editorId === $ownerId) {
            return $dealsOfOwner;
        }

        $editor        = $this->userRepository->find($editorId);
        $dealsOfEditor = $editor instanceof User ? $this->getDealsOfUser($editor) : self::NOBODY;
        if (null === $dealsOfOwner || null === $dealsOfEditor) {
            return $dealsOfOwner ?? $dealsOfEditor;
        }

        // Each of them sees only their own deals, so there are none that both see
        return self::NOBODY;
    }

    private function getDealsOfUser(User $user): ?int
    {
        if ($user->isAdmin()) {
            return null;
        }

        // Not CorePermissions::isGranted(): it remembers the answer for one user and gives it for the next one
        $granted     = $this->permissionRepository->getPermissionsByRole($user->getRole())['mautomic_crm'] ?? [];
        $permissions = $this->security->getPermissionObject('mautomic_crm');
        if ($permissions->isGranted($granted, 'deals', 'viewother')) {
            return null;
        }

        return $permissions->isGranted($granted, 'deals', 'viewown') ? (int) $user->getId() : self::NOBODY;
    }
}
