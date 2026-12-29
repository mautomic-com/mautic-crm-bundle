<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Command;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\UserBundle\Entity\UserRepository;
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
    description: 'Finish imports of deals, tasks and notes that were started in Mautic when nobody has their page open, and delete files older than 30 days.',
)]
class ImportCommand extends Command
{
    private const SECONDS = 20;

    public function __construct(
        private ImportRepository $imports,
        private ImportRunner $runner,
        private UserTokenSetter $userTokenSetter,
        private UserHelper $userHelper,
        private UserRepository $users,
        private CoreParametersHelper $parameters,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $failed = false;
        $userId = null;
        $zone   = date_default_timezone_get();

        $this->runner->deleteOld();

        foreach ($this->imports->findRunningIds() as $id) {
            while (null !== ($import = $this->imports->reload($id)) && Import::STATUS_RUNNING === $import->getStatus()) {
                // Mautic remembers permissions until the end of the command
                if (null !== $userId && $userId !== $import->getAddedBy()) {
                    $io->info(sprintf('%s was started by another person. The next run of this command goes on with it.', $import->getName()));
                    break;
                }

                if (null === $this->users->find($import->getAddedBy())) {
                    $io->error(sprintf('%s cannot be imported: the user who started it does not exist any more.', $import->getName()));
                    $this->runner->stop($import);
                    $failed = true;
                    break;
                }

                // The records belong to whoever started the import, with this person's permissions
                $this->userTokenSetter->setUser($import->getAddedBy());
                // As in the browser, 9:30 in the file is 9:30 for this person
                date_default_timezone_set($this->userHelper->getUser()?->getTimezone() ?: $this->parameters->get('default_timezone') ?: 'UTC');
                try {
                    if (!$this->runner->run($import, self::SECONDS)) {
                        $io->info(sprintf('%s is being imported by somebody else.', $import->getName()));
                        break;
                    }
                    $userId = $import->getAddedBy();
                } catch (ImportException $e) {
                    $io->error(sprintf('%s cannot be imported: %s', $import->getName(), $e->getMessage()));
                    $this->runner->stop($import);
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

        date_default_timezone_set($zone);

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
