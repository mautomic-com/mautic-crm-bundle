<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\PluginBundle\Event\PluginInstallEvent;
use Mautic\PluginBundle\Event\PluginUpdateEvent;
use Mautic\PluginBundle\PluginEvents;
use MauticPlugin\MautomicCrmBundle\Entity\LostReason;
use MauticPlugin\MautomicCrmBundle\Entity\LostReasonRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Gives every installation a list of reasons to start with. From then on the list belongs to the user.
 */
class DefaultLostReasonsSubscriber implements EventSubscriberInterface
{
    public const REASONS = ['Price too high', 'Chose a competitor', 'No budget', 'No response', 'Bad timing'];

    private const BUNDLE = 'MautomicCrmBundle';

    private const SINCE = '1.0.6-beta';

    public function __construct(
        private LostReasonRepository $lostReasonRepository,
    ) {
    }

    /**
     * Runs after Mautic has created or updated the tables of the plugin.
     *
     * @return array<string, array{string, int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            PluginEvents::ON_PLUGIN_INSTALL => ['onInstall', -10],
            PluginEvents::ON_PLUGIN_UPDATE  => ['onUpdate', -10],
        ];
    }

    public function onInstall(PluginInstallEvent $event): void
    {
        if (self::BUNDLE === $event->getPlugin()->getBundle()) {
            $this->addReasons();
        }
    }

    public function onUpdate(PluginUpdateEvent $event): void
    {
        if (self::BUNDLE === $event->getPlugin()->getBundle() && version_compare($event->getOldVersion(), self::SINCE, '<')) {
            $this->addReasons();
        }
    }

    private function addReasons(): void
    {
        if ($this->lostReasonRepository->count([]) > 0) {
            return;
        }

        $reasons = [];
        foreach (self::REASONS as $index => $name) {
            $reason = new LostReason();
            $reason->setName($name);
            $reason->setOrder($index + 1);
            $reason->setIsPublished(true);
            $reason->setDateAdded(new \DateTime());
            $reasons[] = $reason;
        }

        $this->lostReasonRepository->saveEntities($reasons);
    }
}
