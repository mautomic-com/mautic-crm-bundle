<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Command;

use MauticPlugin\MautomicCrmBundle\Entity\NoteRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'mautomic:notes:delete-lost',
    description: 'Delete notes that no page shows, because their deal and contact were deleted by a version before 1.0.13-beta.',
)]
class DeleteLostNotesCommand extends Command
{
    public function __construct(
        private readonly NoteRepository $notes,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Delete them without asking. They cannot be restored.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io  = new SymfonyStyle($input, $output);
        $ids = $this->notes->findWithoutPlace();
        if ([] === $ids) {
            $io->success('There are no such notes.');

            return Command::SUCCESS;
        }

        if (!$input->getOption('force') && !$io->confirm(sprintf('Delete %d note(s)? They cannot be restored.', \count($ids)), false)) {
            $io->note(sprintf('%d note(s) found, nothing was deleted.', \count($ids)));

            return Command::SUCCESS;
        }

        $this->notes->deleteByIds($ids);
        $io->success(sprintf('%d note(s) deleted.', \count($ids)));

        return Command::SUCCESS;
    }
}
