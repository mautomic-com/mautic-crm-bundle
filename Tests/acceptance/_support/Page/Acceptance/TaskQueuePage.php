<?php

declare(strict_types=1);

namespace MautomicCrmTests\Page\Acceptance;

class TaskQueuePage
{
    // URLs
    public static string $newURL = '/s/mautomic/task-queues/new';

    // Form fields
    public static string $nameField = '#task_queue_name';

    // Focus mode
    public static string $focusCard  = '#focusCard';
    public static string $doneButton = '#focusCard button[value="completed"]';
    public static string $skipButton = '#focusCard button[value="skipped"]';

    public static function viewURL(int $id): string
    {
        return "/s/mautomic/task-queues/view/{$id}";
    }

    public static function focusURL(int $id): string
    {
        return "/s/mautomic/task-queues/focus/{$id}";
    }

    public static function itemRow(string $taskTitle): string
    {
        return "//tr[.//a[normalize-space()='{$taskTitle}']]";
    }
}
