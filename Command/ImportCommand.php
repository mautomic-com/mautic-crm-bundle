<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Command;

use Mautic\UserBundle\Security\UserTokenSetter;
use MauticPlugin\MautomicCrmBundle\Entity\Import;
use MauticPlugin\MautomicCrmBundle\Entity\ImportRepository;
use MauticPlugin\MautomicCrmBundle\Import\ImportException;
use MauticPlugin\MautomicCrmBundle\Import\ImportRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'mautomic:import',
    description: 'Finish imports of deals, tasks and notes that were started in Mautic when nobody has their page open.',
)]
class ImportCommand extends Command
{
    private const SECONDS = 20;

    public function __construct(
        private ImportRepository $imports,
        private ImportRunner $runner,
        private UserTokenSetter $userTokenSetter,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $failed = false;

        foreach ($this->imports->findRunningIds() as $id) {
            while (null !== ($import = $this->imports->reload($id)) && Import::STATUS_RUNNING === $import->getStatus()) {
                // The records belong to whoever started the import, with this person's permissions
                $this->userTokenSetter->setUser($import->getAddedBy());
                try {
                    if (!$this->runner->run($import, self::SECONDS)) {
                        $io->info(sprintf('%s is being imported by somebody else.', $import->getName()));
                        break;
                    }
                } catch (ImportException $e) {
                    $io->error(sprintf('%s cannot be imported: %s', $import->getName(), $e->getMessage()));
                    $failed = true;
                    break;
                }

                if (!$this->imports->canSaveMore()) {
                    $io->warning('A row could not be saved. Run the command again to go on with the next one.');

                    return Command::FAILURE;
                }
            }

            if (Import::STATUS_DONE === $import?->getStatus()) {
                $io->success(sprintf('%s: %d created, %d updated, %d skipped.', $import->getName(), $import->getCreated(), $import->getUpdated(), $import->getSkipped()));
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
