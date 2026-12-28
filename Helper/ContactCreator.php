<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\LeadBundle\DataObject\LeadManipulator;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\UserBundle\Entity\User;

/**
 * Creates a contact like Mautic's own form: the user owns it and is named in its history.
 */
final class ContactCreator
{
    public function __construct(private readonly LeadModel $contactModel)
    {
    }

    public function create(User $user, string $email, ?string $firstName, ?string $lastName): Lead
    {
        $contact = new Lead();
        $contact->setOwner($user);
        $contact->setManipulator(new LeadManipulator('lead', 'lead', null, $user->getName()));
        $this->contactModel->setFieldValues($contact, array_filter([
            'email'     => $email,
            'firstname' => $firstName,
            'lastname'  => $lastName,
        ]), true, false);
        $this->contactModel->saveEntity($contact);

        return $contact;
    }
}
