<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\EmailBundle\Helper\MailHelper;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\UserModel;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Reminds the person a task is assigned to: a notification in Mautic, and an email when that person wants one.
 */
final class TaskReminder
{
    private const EMAIL_PREFERENCE = 'mautomic_crm_reminder_email';

    public function __construct(
        private readonly NotificationModel $notificationModel,
        private readonly UserModel $userModel,
        private readonly MailHelper $mailHelper,
        private readonly CoreParametersHelper $coreParametersHelper,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $router,
        private readonly Environment $twig,
    ) {
    }

    /**
     * @return bool false when the email could not be sent
     */
    public function send(Task $task, User $owner): bool
    {
        $locale  = $owner->getLocale() ?: (string) $this->coreParametersHelper->get('locale', 'en_US');
        $dueDate = $this->formatDueDate($task, $owner);
        $title   = (string) $task->getTitle();
        $link    = $this->router->generate('mautic_mautomic_crm_task_action', ['objectAction' => 'view', 'objectId' => $task->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
        $due     = null === $dueDate
            ? $this->translator->trans('mautomic_crm.task.reminder.no_due_date', [], null, $locale)
            : $this->translator->trans('mautomic_crm.task.reminder.due_on', ['%date%' => $dueDate], null, $locale);

        $this->notificationModel->addNotification(
            sprintf('%s <a href="%s">%s</a>', $due, $link, $this->translator->trans('mautomic_crm.task.reminder.open', [], null, $locale)),
            'mautomic_crm',
            false,
            htmlspecialchars($title),
            'ri-task-line',
            null,
            $owner,
        );

        if (!$this->wantsEmail($owner) || !$owner->isPublished() || !$owner->getEmail()) {
            return true;
        }

        $mailer = $this->mailHelper->getMailer();
        $mailer->setTo([$owner->getEmail() => $owner->getName()]);
        $mailer->setSubject($this->translator->trans('mautomic_crm.task.reminder.subject', ['%title%' => $title], null, $locale));
        $mailer->setBody($this->twig->render('@MautomicCrm/Task/reminder_email.html.twig', [
            'task'         => $task,
            'due'          => $due,
            'link'         => $link,
            'settingsLink' => $this->router->generate('mautic_mautomic_crm_task_queue_index', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'locale'       => $locale,
        ]), 'text/html', null, true);
        $mailer->parsePlainText();

        return $mailer->send();
    }

    public function wantsEmail(User $user): bool
    {
        return (bool) $this->userModel->getPreference(self::EMAIL_PREFERENCE, false, $user);
    }

    public function setWantsEmail(User $user, bool $wantsEmail): void
    {
        $this->userModel->setPreference(self::EMAIL_PREFERENCE, $wantsEmail, $user);
    }

    private function formatDueDate(Task $task, User $owner): ?string
    {
        if (null === $task->getDueDate()) {
            return null;
        }

        $timezone = $owner->getTimezone() ?: $this->coreParametersHelper->get('default_timezone') ?: date_default_timezone_get();

        return \DateTime::createFromInterface($task->getDueDate())->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d H:i');
    }
}
