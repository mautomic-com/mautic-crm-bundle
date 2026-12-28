<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\DTO\GlobalSearchFilterDTO;
use Mautic\CoreBundle\Event\GlobalSearchEvent;
use Mautic\CoreBundle\Service\GlobalSearch;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use MauticPlugin\MautomicCrmBundle\Model\TaskModel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Deals and tasks in the search at the top of Mautic.
 */
class SearchSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private DealModel $dealModel,
        private TaskModel $taskModel,
        private GlobalSearch $globalSearch,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CoreEvents::GLOBAL_SEARCH => ['onGlobalSearch', 0],
        ];
    }

    public function onGlobalSearch(GlobalSearchEvent $event): void
    {
        $filter = new GlobalSearchFilterDTO($event->getSearchString());
        $groups = [
            'mautomic_crm.deal.list' => $this->globalSearch->performSearch($filter, $this->dealModel, '@MautomicCrm/Search/deal.html.twig'),
            'mautomic_crm.task.list' => $this->globalSearch->performSearch($filter, $this->taskModel, '@MautomicCrm/Search/task.html.twig'),
        ];
        foreach ($groups as $header => $results) {
            if ([] !== $results) {
                $event->addResults($header, $results);
            }
        }
    }
}
