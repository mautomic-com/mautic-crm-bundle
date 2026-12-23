<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\LeadBundle\Entity\Lead;

/**
 * Replaces {contactfield=...} in the names of what campaigns create.
 */
final class ContactTokens
{
    public static function replace(string $template, Lead $contact): string
    {
        return (string) preg_replace_callback(
            '/\{contactfield=(\w+)\}/',
            static function (array $matches) use ($contact): string {
                $field = $matches[1];

                $value = match ($field) {
                    'firstname'  => $contact->getFirstname(),
                    'lastname'   => $contact->getLastname(),
                    'email'      => $contact->getEmail(),
                    'company'    => $contact->getCompany(),
                    'city'       => $contact->getCity(),
                    'country'    => $contact->getCountry(),
                    'phone'      => $contact->getPhone(),
                    default      => $contact->getFieldValue($field),
                };

                return (string) ($value ?? '');
            },
            $template,
        );
    }
}
