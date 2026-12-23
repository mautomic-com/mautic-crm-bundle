<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Event;

use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use Symfony\Contracts\EventDispatcher\Event;

final class DealStageChangedEvent extends Event
{
    public function __construct(
        private readonly DealStageChange $change,
    ) {
    }

    public function getChange(): DealStageChange
    {
        return $this->change;
    }
}
