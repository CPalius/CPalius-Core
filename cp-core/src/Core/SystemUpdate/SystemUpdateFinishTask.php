<?php

declare(strict_types=1);

namespace App\Core\SystemUpdate;

use App\Core\Cron\Attribute\CpCronJob;

/**
 * Safety net for the second half of an update.
 *
 * The browser normally finishes an update the moment the files are in place. If the administrator closed the
 * tab in between, the site would sit under maintenance until they came back; this job finishes it instead.
 * Cron requests stay reachable during that window (see UpdateGate).
 */
final class SystemUpdateFinishTask
{
    public function __construct(
        private readonly SystemUpdater $updater,
    ) {
    }

    #[CpCronJob(schedule: '* * * * *', name: 'core.system_update_finish', description: 'Finish a system update whose files are in place but whose database step has not run')]
    public function execute(): string
    {
        $store = $this->updater->store();

        if ($store->state()['status'] !== UpdateStore::STATUS_AWAITING_FINISH || $store->isRunning()) {
            return 'No system update is waiting.';
        }

        // Give the browser a moment to do it first, so the administrator watches the progress live.
        $updatedAt = strtotime((string) ($store->state()['updated_at'] ?? '')) ?: 0;
        if (time() - $updatedAt < 90) {
            return 'A system update is waiting; leaving it to the open browser for now.';
        }

        $this->updater->finish();

        return 'System update finished: '.$store->state()['status'].'.';
    }
}
