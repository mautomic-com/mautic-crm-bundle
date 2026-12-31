<?php

declare(strict_types=1);

return [
    'name'        => 'Mautomic CRM',
    'description' => 'HubSpot-style CRM for Mautic — deals, pipelines, tasks, and notes.',
    'version'     => '1.0.15-beta',
    'author'      => 'Mautomic',

    'routes' => [
        'main' => [
            'mautic_mautomic_crm_dashboard_index' => [
                'path'       => '/mautomic/dashboard',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\DashboardController::indexAction',
            ],
            'mautic_mautomic_crm_inbox_sync' => [
                'path'         => '/mautomic/inbox/sync',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\InboxController::syncAction',
                'method'       => 'POST',
            ],
            'mautic_mautomic_crm_inbox_status' => [
                'path'         => '/mautomic/inbox/status',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\InboxController::statusAction',
                'method'       => 'POST',
            ],
            'mautic_mautomic_crm_inbox_view' => [
                'path'         => '/mautomic/inbox/conversation/{threadId}',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\InboxController::viewAction',
                'requirements' => ['threadId' => '\d+'],
            ],
            'mautic_mautomic_crm_inbox_save' => [
                'path'         => '/mautomic/inbox/conversation/{threadId}/save',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\InboxController::saveAction',
                'method'       => 'POST',
                'requirements' => ['threadId' => '\d+'],
            ],
            'mautic_mautomic_crm_inbox_reply' => [
                'path'         => '/mautomic/inbox/conversation/{threadId}/reply',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\InboxController::replyAction',
                'method'       => 'POST',
                'requirements' => ['threadId' => '\d+'],
            ],
            'mautic_mautomic_crm_inbox_contact' => [
                'path'         => '/mautomic/inbox/conversation/{threadId}/contact',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\InboxController::contactAction',
                'method'       => 'POST',
                'requirements' => ['threadId' => '\d+'],
            ],
            'mautic_mautomic_crm_inbox_deal' => [
                'path'         => '/mautomic/inbox/conversation/{threadId}/deal',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\InboxController::dealAction',
                'method'       => 'POST',
                'requirements' => ['threadId' => '\d+'],
            ],
            'mautic_mautomic_crm_inbox_attachment' => [
                'path'         => '/mautomic/inbox/message/{messageId}/attachment/{number}',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\InboxController::attachmentAction',
                'requirements' => ['messageId' => '\d+', 'number' => '\d+'],
            ],
            'mautic_mautomic_crm_inbox_index' => [
                'path'         => '/mautomic/inbox/{page}',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\InboxController::indexAction',
                'requirements' => ['page' => '\d+'],
            ],
            'mautic_mautomic_crm_pipeline_index' => [
                'path'       => '/mautomic/pipelines/{page}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\PipelineController::indexAction',
            ],
            'mautic_mautomic_crm_pipeline_action' => [
                'path'       => '/mautomic/pipelines/{objectAction}/{objectId}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\PipelineController::executeAction',
            ],
            'mautic_mautomic_crm_deal_stage_change' => [
                'path'       => '/mautomic/deals/{objectId}/stage',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\DealController::quickStageChangeAction',
                'method'     => 'POST',
            ],
            'mautic_mautomic_crm_deal_person_add' => [
                'path'         => '/mautomic/deals/{dealId}/people',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\DealPersonController::addAction',
                'method'       => 'POST',
                'requirements' => ['dealId' => '\d+'],
            ],
            'mautic_mautomic_crm_deal_person_lookup' => [
                'path'         => '/mautomic/deals/{dealId}/people/lookup',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\DealPersonController::lookupAction',
                'method'       => 'POST',
                'requirements' => ['dealId' => '\d+'],
            ],
            'mautic_mautomic_crm_deal_person_new' => [
                'path'         => '/mautomic/deals/{dealId}/people/new',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\DealPersonController::newAction',
                'method'       => 'POST',
                'requirements' => ['dealId' => '\d+'],
            ],
            'mautic_mautomic_crm_deal_person_update' => [
                'path'         => '/mautomic/deals/{dealId}/people/{personId}',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\DealPersonController::updateAction',
                'method'       => 'POST',
                'requirements' => ['dealId' => '\d+', 'personId' => '\d+'],
            ],
            'mautic_mautomic_crm_deal_file_add' => [
                'path'         => '/mautomic/deals/{dealId}/files',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\DealFileController::addAction',
                'method'       => 'POST',
                'requirements' => ['dealId' => '\d+'],
            ],
            'mautic_mautomic_crm_deal_file_download' => [
                'path'         => '/mautomic/deals/{dealId}/files/{fileId}',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\DealFileController::downloadAction',
                'method'       => 'GET',
                'requirements' => ['dealId' => '\d+', 'fileId' => '\d+'],
            ],
            'mautic_mautomic_crm_deal_file_delete' => [
                'path'         => '/mautomic/deals/{dealId}/files/{fileId}/delete',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\DealFileController::deleteAction',
                'method'       => 'POST',
                'requirements' => ['dealId' => '\d+', 'fileId' => '\d+'],
            ],
            'mautic_mautomic_crm_deal_export' => [
                'path'       => '/mautomic/deals/export',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\DealExportController::indexAction',
            ],
            'mautic_mautomic_crm_deal_export_download' => [
                'path'       => '/mautomic/deals/export/csv',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\DealExportController::downloadAction',
                'method'     => 'POST',
            ],
            'mautic_mautomic_crm_assistant' => [
                'path'       => '/mautomic/assistant',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\AssistantController::indexAction',
            ],
            'mautic_mautomic_crm_assistant_delete' => [
                'path'         => '/mautomic/assistant/{keyId}/delete',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\AssistantController::deleteAction',
                'method'       => 'POST',
                'requirements' => ['keyId' => '\d+'],
            ],
            'mautic_mautomic_crm_goal_index' => [
                'path'       => '/mautomic/goals',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\GoalController::indexAction',
            ],
            'mautic_mautomic_crm_import_file' => [
                'path'         => '/mautomic/imports/file/{importId}',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\ImportController::viewAction',
                'requirements' => ['importId' => '\d+'],
            ],
            'mautic_mautomic_crm_import_run' => [
                'path'         => '/mautomic/imports/file/{importId}/run',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\ImportController::runAction',
                'method'       => 'POST',
                'requirements' => ['importId' => '\d+'],
            ],
            'mautic_mautomic_crm_import_skipped' => [
                'path'         => '/mautomic/imports/file/{importId}/skipped',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\ImportController::skippedAction',
                'method'       => 'GET',
                'requirements' => ['importId' => '\d+'],
            ],
            'mautic_mautomic_crm_import_delete' => [
                'path'         => '/mautomic/imports/file/{importId}/delete',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\ImportController::deleteAction',
                'method'       => 'POST',
                'requirements' => ['importId' => '\d+'],
            ],
            'mautic_mautomic_crm_import_index' => [
                'path'         => '/mautomic/imports/{type}',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\ImportController::indexAction',
                'requirements' => ['type' => 'deals|tasks|notes'],
            ],
            'mautic_mautomic_crm_deal_view_save' => [
                'path'       => '/mautomic/deals/views',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\DealViewController::saveAction',
                'method'     => 'POST',
            ],
            'mautic_mautomic_crm_deal_view_delete' => [
                'path'         => '/mautomic/deals/views/{viewId}/delete',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\DealViewController::deleteAction',
                'method'       => 'POST',
                'requirements' => ['viewId' => '\d+'],
            ],
            'mautic_mautomic_crm_deal_index' => [
                'path'       => '/mautomic/deals/{page}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\DealController::indexAction',
            ],
            'mautic_mautomic_crm_deal_action' => [
                'path'         => '/mautomic/deals/{objectAction}/{objectId}',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\DealController::executeAction',
                'requirements' => [
                    'objectAction' => '[a-zA-Z]+',
                ],
            ],
            'mautic_mautomic_crm_task_index' => [
                'path'       => '/mautomic/tasks/{page}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\TaskController::indexAction',
            ],
            'mautic_mautomic_crm_task_complete' => [
                'path'         => '/mautomic/tasks/{taskId}/complete',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\TaskCompletionController::toggleAction',
                'method'       => 'POST',
                'requirements' => ['taskId' => '\d+'],
            ],
            'mautic_mautomic_crm_task_action' => [
                'path'       => '/mautomic/tasks/{objectAction}/{objectId}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\TaskController::executeAction',
            ],
            'mautic_mautomic_crm_task_queue_index' => [
                'path'       => '/mautomic/task-queues/{page}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\TaskQueueController::indexAction',
            ],
            'mautic_mautomic_crm_task_queue_action' => [
                'path'       => '/mautomic/task-queues/{objectAction}/{objectId}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\TaskQueueController::executeAction',
            ],
            'mautic_mautomic_crm_note_action' => [
                'path'       => '/mautomic/notes/{objectAction}/{objectId}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\NoteController::executeAction',
            ],
            'mautic_mautomic_crm_settings_index' => [
                'path'       => '/mautomic-crm/settings',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\SettingsController::indexAction',
            ],
            'mautic_mautomic_crm_hubspot' => [
                'path'       => '/mautomic-crm/settings/hubspot',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\HubSpotController::indexAction',
            ],
            'mautic_mautomic_crm_deal_field_index' => [
                'path'       => '/mautomic-crm/settings/deal-fields/{page}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\DealFieldController::indexAction',
            ],
            'mautic_mautomic_crm_deal_field_action' => [
                'path'       => '/mautomic-crm/settings/deal-fields/{objectAction}/{objectId}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\DealFieldController::executeAction',
            ],
            'mautic_mautomic_crm_mail_apps' => [
                'path'       => '/mautomic-crm/settings/mailbox-apps',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\MailboxSignInController::appsAction',
            ],
            'mautic_mautomic_crm_mailbox_sign_in' => [
                'path'         => '/mautomic-crm/settings/mailbox-sign-in/{objectId}',
                'controller'   => 'MauticPlugin\MautomicCrmBundle\Controller\MailboxSignInController::startAction',
                'method'       => 'POST',
                'requirements' => ['objectId' => '\d+'],
            ],
            // People enter this address at Google and Microsoft, so it can't change
            'mautic_mautomic_crm_mailbox_signed_in' => [
                'path'       => '/mautomic-crm/mailbox-signed-in',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\MailboxSignInController::finishAction',
                'method'     => 'GET',
            ],
            'mautic_mautomic_crm_mailbox_index' => [
                'path'       => '/mautomic-crm/settings/mailboxes/{page}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\MailboxController::indexAction',
            ],
            'mautic_mautomic_crm_mailbox_action' => [
                'path'       => '/mautomic-crm/settings/mailboxes/{objectAction}/{objectId}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\MailboxController::executeAction',
            ],
            'mautic_mautomic_crm_lost_reason_index' => [
                'path'       => '/mautomic-crm/settings/lost-reasons/{page}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\LostReasonController::indexAction',
            ],
            'mautic_mautomic_crm_lost_reason_action' => [
                'path'       => '/mautomic-crm/settings/lost-reasons/{objectAction}/{objectId}',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\LostReasonController::executeAction',
            ],
        ],
        'public' => [
            'mautic_mautomic_crm_mcp' => [
                'path'       => '/mautomic/mcp',
                'controller' => 'MauticPlugin\MautomicCrmBundle\Controller\McpController::handleAction',
            ],
        ],
        'api' => [
            'mautomic_api_forecast' => [
                'path'       => '/mautomic/forecast',
                'controller' => MauticPlugin\MautomicCrmBundle\Controller\Api\ForecastApiController::class.'::getAction',
                'method'     => 'GET',
            ],
            'mautomic_api_pipelines' => [
                'standard_entity' => true,
                'name'            => 'mautomic_pipelines',
                'path'            => '/mautomic/pipelines',
                'controller'      => MauticPlugin\MautomicCrmBundle\Controller\Api\PipelineApiController::class,
            ],
            'mautomic_api_deals' => [
                'standard_entity' => true,
                'name'            => 'mautomic_deals',
                'path'            => '/mautomic/deals',
                'controller'      => MauticPlugin\MautomicCrmBundle\Controller\Api\DealApiController::class,
            ],
            'mautomic_api_tasks' => [
                'standard_entity' => true,
                'name'            => 'mautomic_tasks',
                'path'            => '/mautomic/tasks',
                'controller'      => MauticPlugin\MautomicCrmBundle\Controller\Api\TaskApiController::class,
            ],
            'mautomic_api_notes' => [
                'standard_entity' => true,
                'name'            => 'mautomic_notes',
                'path'            => '/mautomic/notes',
                'controller'      => MauticPlugin\MautomicCrmBundle\Controller\Api\NoteApiController::class,
            ],
            'mautomic_api_task_queues' => [
                'standard_entity' => true,
                'name'            => 'mautomic_task_queues',
                'path'            => '/mautomic/task-queues',
                'controller'      => MauticPlugin\MautomicCrmBundle\Controller\Api\TaskQueueApiController::class,
            ],
            'mautomic_api_deal_fields' => [
                'standard_entity' => true,
                'name'            => 'mautomic_deal_fields',
                'path'            => '/mautomic/deal-fields',
                'controller'      => MauticPlugin\MautomicCrmBundle\Controller\Api\DealFieldApiController::class,
            ],
        ],
    ],

    'menu' => [
        'main' => [
            'mautomic_crm.crm' => [
                'id'        => 'mautomic_crm_root',
                'iconClass' => 'ri-briefcase-line',
                'access'    => ['mautomic_crm:deals:view', 'mautomic_crm:pipelines:view', 'mautomic_crm:tasks:view', 'mautomic_crm:inbox:enable'],
                'priority'  => 60,
            ],
            'mautomic_crm.dashboard' => [
                'route'    => 'mautic_mautomic_crm_dashboard_index',
                'access'   => 'mautomic_crm:deals:view',
                'parent'   => 'mautomic_crm.crm',
                'priority' => 50,
            ],
            'mautomic_crm.inbox' => [
                'route'    => 'mautic_mautomic_crm_inbox_index',
                'access'   => 'mautomic_crm:inbox:enable',
                'parent'   => 'mautomic_crm.crm',
                'priority' => 45,
            ],
            'mautomic_crm.deals' => [
                'route'    => 'mautic_mautomic_crm_deal_index',
                'access'   => 'mautomic_crm:deals:view',
                'parent'   => 'mautomic_crm.crm',
                'priority' => 40,
            ],
            'mautomic_crm.pipelines' => [
                'route'    => 'mautic_mautomic_crm_pipeline_index',
                'access'   => 'mautomic_crm:pipelines:view',
                'parent'   => 'mautomic_crm.crm',
                'priority' => 30,
            ],
            'mautomic_crm.tasks' => [
                'route'    => 'mautic_mautomic_crm_task_index',
                'access'   => 'mautomic_crm:tasks:view',
                'parent'   => 'mautomic_crm.crm',
                'priority' => 20,
            ],
            'mautomic_crm.task_queues' => [
                'route'    => 'mautic_mautomic_crm_task_queue_index',
                'access'   => 'mautomic_crm:tasks:view',
                'parent'   => 'mautomic_crm.crm',
                'priority' => 10,
            ],
        ],
        'admin' => [
            'mautomic_crm.settings' => [
                'id'        => 'mautomic_crm_settings',
                'iconClass' => 'ri-settings-3-line',
                'route'     => 'mautic_mautomic_crm_settings_index',
                'access'    => 'mautomic_crm:settings:edit',
                'priority'  => 18,
            ],
        ],
    ],

    'parameters' => [
        // Files attached to deals. Keep it out of the public folder and in your backups.
        'mautomic_crm_files_dir' => '%kernel.project_dir%/var/mautomic_crm/files',
    ],

    'categories' => [
        'plugin:mautomicCrm' => [
            'label' => 'mautomic_crm.deals',
            'class' => MauticPlugin\MautomicCrmBundle\Entity\Deal::class,
        ],
    ],
];
