<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Campaign;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Tracker\ContactTracker;

/**
 * Tells Mautic's campaigns that a decision is about a person on a deal, not about whoever sends the request.
 *
 * Mautic's own tracker can't do that: it knows no contact at all when the user has blocked tracking in their browser,
 * and changing it could mix up the visitor whose form started the campaign.
 */
class DealContactTracker extends ContactTracker
{
    private ?Lead $person = null;

    public function getContact(): ?Lead
    {
        return $this->person;
    }

    public function setSystemContact(?Lead $lead = null): void
    {
        parent::setSystemContact($lead); // also loads the contact's fields

        $this->person = $lead;
    }
}
