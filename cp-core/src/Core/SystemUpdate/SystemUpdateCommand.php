<?php

declare(strict_types=1);

namespace App\Core\SystemUpdate;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'cp:system-update', description: 'Update the system like the AACP button does: check, download, verify, apply, migrate.')]
final class SystemUpdateCommand extends Command
{
    public function __construct(
        private readonly SystemUpdater $updater,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::OPTIONAL, 'run (default) | finish | resume | database | status', 'run');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $store = $this->updater->store();

        try {
            switch ((string) $input->getArgument('action')) {
                case 'status':
                    $state = $store->state();
                    $io->writeln(\sprintf('%s / %s %d%% %s', $state['status'], $state['phase'], $state['progress'], $state['message']));

                    return Command::SUCCESS;

                case 'finish':
                    $this->updater->finish();
                    break;

                case 'resume':
                    $this->updater->resume();
                    break;

                case 'database':
                    $this->updater->updateDatabase();
                    break;

                default:
                    $this->updater->begin();
                    $this->updater->execute();

                    // The new code has to run the second half; this process still holds the old one.
                    if ($store->state()['status'] === UpdateStore::STATUS_AWAITING_FINISH) {
                        $io->writeln('Files are in place. Run "cp:system-update finish" to complete the update.');
                    }
            }
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $state = $store->state();
        $io->writeln($state['status'].': '.$state['message']);

        return \in_array($state['status'], [UpdateStore::STATUS_FAILED, UpdateStore::STATUS_INTERRUPTED], true) ? Command::FAILURE : Command::SUCCESS;
    }
}
