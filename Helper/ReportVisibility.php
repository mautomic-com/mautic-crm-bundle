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
 * A report sent on a schedule is made by a cron job, where nobody is logged in: it has the deals its author may see.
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
            return $this->getDealsOfAuthor((int) $report->getCreatedBy());
        }

        return $this->visibility->canView('deals') ? $this->visibility->onlyOf('deals') : self::NOBODY;
    }

    private function getDealsOfAuthor(int $authorId): ?int
    {
        $author = $authorId > 0 ? $this->userRepository->find($authorId) : null;
        // Somebody who can't sign in any more can't see deals either
        if (!$author instanceof User || !$author->isPublished()) {
            return self::NOBODY;
        }

        if ($author->isAdmin()) {
            return null;
        }

        // Not CorePermissions::isGranted(): it remembers the answer for one user and gives it for the next one
        $granted     = $this->permissionRepository->getPermissionsByRole($author->getRole())['mautomic_crm'] ?? [];
        $permissions = $this->security->getPermissionObject('mautomic_crm');
        if ($permissions->isGranted($granted, 'deals', 'viewother')) {
            return null;
        }

        return $permissions->isGranted($granted, 'deals', 'viewown') ? $authorId : self::NOBODY;
    }
}
