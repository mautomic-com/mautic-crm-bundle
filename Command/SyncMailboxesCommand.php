<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Command;

use MauticPlugin\MautomicCrmBundle\Entity\MailboxRepository;
use MauticPlugin\MautomicCrmBundle\Mail\MailboxSync;
use MauticPlugin\MautomicCrmBundle\Mail\MailException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(
    name: 'mautomic:mailboxes:sync',
    description: 'Bring new messages from the connected mailboxes into the CRM inbox.',
)]
class SyncMailboxesCommand extends Command
{
    public function __construct(
        private MailboxRepository $mailboxes,
        private MailboxSync $sync,
        private TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'Seconds for each mailbox. The next run goes on with the rest.', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $failed = false;

        foreach ($this->mailboxes->findPublished() as $mailbox) {
            $new = $this->sync->sync($mailbox, max(1, (int) $input->getOption('time-limit')));
            if (null === $new) {
                $io->info(sprintf('%s is being read by somebody else.', $mailbox->getEmail()));
            } elseif (null !== $mailbox->getError()) {
                $failed    = true;
                $exception = new MailException($mailbox->getError(), (string) $mailbox->getImapHost(), (string) $mailbox->getErrorDetail());
                $io->error(sprintf('%s: %s', $mailbox->getEmail(), $this->translator->trans($exception->getMessage(), $exception->getParameters())));
            } else {
                $io->success(sprintf('%s: %d new message(s).', $mailbox->getEmail(), $new));
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
