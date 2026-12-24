<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Command;

use MauticPlugin\MautomicCrmBundle\Entity\TaskRepository;
use MauticPlugin\MautomicCrmBundle\Helper\TaskReminder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'mautomic:tasks:send-reminders',
    description: 'Send reminders for tasks: a notification in Mautic, and an email to users who turned emails on.',
)]
class SendTaskRemindersCommand extends Command
{
    public function __construct(
        private TaskRepository $taskRepository,
        private TaskReminder $taskReminder,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $sent   = 0;
        $failed = [];

        foreach ($this->taskRepository->findTasksNeedingReminder(new \DateTime()) as $task) {
            if (!$this->taskRepository->claimReminder($task)) {
                continue;
            }

            $owner = $task->getOwner();
            if (null === $owner) {
                continue;
            }

            if (!$this->taskReminder->send($task, $owner)) {
                $failed[] = $task->getId();
            }

            ++$sent;
        }

        if (0 === $sent) {
            $io->info('No task reminders to send.');

            return Command::SUCCESS;
        }

        $io->success(sprintf('Sent %d task reminder(s).', $sent));

        if ([] !== $failed) {
            $io->error(sprintf('The email could not be sent for these tasks, only the notification in Mautic: %s. See the Mautic log.', implode(', ', $failed)));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
