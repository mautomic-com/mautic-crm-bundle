<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\EmailBundle\Exception\InvalidEmailException;
use Mautic\EmailBundle\Helper\EmailValidator;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;

/**
 * Tells what adding a person to a deal by email would do.
 */
final class PersonLookup
{
    /** Not an email address. */
    public const INVALID = 'invalid';

    /** Nobody has this address, so a contact would be created. */
    public const NEW = 'new';

    /** A contact has this address and would be added to the deal. */
    public const EXISTING = 'existing';

    /** The contact is already on the deal. */
    public const ON_DEAL = 'on_deal';

    /** A contact has this address, but the user may not see them. Don't tell the user who it is. */
    public const HIDDEN = 'hidden';

    public function __construct(
        private readonly LeadRepository $contactRepository,
        private readonly LeadModel $contactModel,
        private readonly EmailValidator $emailValidator,
        private readonly CorePermissions $security,
    ) {
    }

    /**
     * @return array{self::*, ?Lead}
     */
    public function find(Deal $deal, string $email): array
    {
        try {
            $this->emailValidator->validate($email);
        } catch (InvalidEmailException) {
            return [self::INVALID, null];
        }

        // Mautic allows several contacts with the same address.
        $contacts = $this->getContacts($email);
        foreach ($contacts as $contact) {
            if ($this->isOnDeal($deal, $contact)) {
                return [self::ON_DEAL, $contact];
            }
        }

        foreach ($contacts as $contact) {
            if ($this->security->hasEntityAccess('lead:leads:viewown', 'lead:leads:viewother', $contact->getPermissionUser())) {
                return [self::EXISTING, $contact];
            }
        }

        return [[] === $contacts ? self::NEW : self::HIDDEN, null];
    }

    /**
     * @return Lead[]
     */
    private function getContacts(string $email): array
    {
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $this->contactRepository->getLeadByEmail($email, true) ?? []);
        sort($ids);

        return array_filter(array_map(fn (int $id): ?Lead => $this->contactModel->getEntity($id), $ids));
    }

    private function isOnDeal(Deal $deal, Lead $contact): bool
    {
        foreach ($deal->getPeople() as $person) {
            if ((int) $person->getContact()->getId() === (int) $contact->getId()) {
                return true;
            }
        }

        return false;
    }
}
