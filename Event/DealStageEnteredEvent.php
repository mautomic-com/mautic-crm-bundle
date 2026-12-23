<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Event;

use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * A deal has reached a stage: it was moved there or created there.
 */
final class DealStageEnteredEvent extends Event
{
    public function __construct(
        private readonly Deal $deal,
        private readonly Stage $stage,
        private readonly bool $isByCampaign,
    ) {
    }

    public function getDeal(): Deal
    {
        return $this->deal;
    }

    public function getStage(): Stage
    {
        return $this->stage;
    }

    public function isByCampaign(): bool
    {
        return $this->isByCampaign;
    }
}
