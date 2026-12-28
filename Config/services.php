<?php

declare(strict_types=1);

use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use MauticPlugin\MautomicCrmBundle\Campaign\DealContactTracker;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    $excludes = [];

    $services->load('MauticPlugin\\MautomicCrmBundle\\', '../')
        ->exclude('../{'.implode(',', array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, $excludes)).'}');

    $services->load('MauticPlugin\\MautomicCrmBundle\\Entity\\', '../Entity/*Repository.php')
        ->tag(Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\ServiceRepositoryCompilerPass::REPOSITORY_SERVICE_TAG);

    // An executioner of our own, so a deal moved while Mautic runs a campaign doesn't disturb that run
    $services->set('mautomic_crm.campaign.real_time_executioner', RealTimeExecutioner::class)
        ->arg('$contactTracker', service(DealContactTracker::class));

    $services->alias('mautic.mautomic_crm.model.pipeline', MauticPlugin\MautomicCrmBundle\Model\PipelineModel::class)->public();
    $services->alias('mautic.mautomic_crm.model.deal', MauticPlugin\MautomicCrmBundle\Model\DealModel::class)->public();
    $services->alias('mautic.mautomic_crm.model.task', MauticPlugin\MautomicCrmBundle\Model\TaskModel::class)->public();
    $services->alias('mautic.mautomic_crm.model.note', MauticPlugin\MautomicCrmBundle\Model\NoteModel::class)->public();
    $services->alias('mautic.mautomic_crm.model.deal_field', MauticPlugin\MautomicCrmBundle\Model\DealFieldModel::class)->public();
    $services->alias('mautic.mautomic_crm.model.lost_reason', MauticPlugin\MautomicCrmBundle\Model\LostReasonModel::class)->public();
    $services->alias('mautic.mautomic_crm.model.mailbox', MauticPlugin\MautomicCrmBundle\Model\MailboxModel::class)->public();
    $services->alias('mautic.mautomic_crm.model.task_queue', MauticPlugin\MautomicCrmBundle\Model\TaskQueueModel::class)->public();
    $services->alias('mautic.mautomic_crm.model.forecast', MauticPlugin\MautomicCrmBundle\Model\ForecastModel::class)->public();
};
