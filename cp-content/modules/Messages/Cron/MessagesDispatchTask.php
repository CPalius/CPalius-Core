<?php

declare(strict_types=1);

namespace Modules\Messages\Cron;

use App\Core\Cron\Attribute\CpCronJob;
use Modules\Messages\Service\MessagesBroadcastService;
use Psr\Log\LoggerInterface;

/** Delivers queued broadcasts in chunks of 100 and greets new members. A failure is logged and the next run continues. */
final class MessagesDispatchTask
{
    public function __construct(
        private readonly MessagesBroadcastService $broadcasts,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[CpCronJob(schedule: '* * * * *', name: 'messages.dispatch', description: 'Messages: deliver queued broadcasts in chunks of 100 and send the welcome message to new members')]
    public function run(): void
    {
        try {
            $this->broadcasts->dispatchDue();
        } catch (\Throwable $e) {
            $this->logger->error('Messages dispatch failed.', ['error' => $e->getMessage()]);
        }
    }
}
