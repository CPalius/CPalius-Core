<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Cron;

use App\Core\Cron\CronLock;
use App\Core\Cron\CronManager;
use App\Core\Cron\CronOverrideSchema;
use App\Core\Cron\CronOverrideStore;
use App\Core\Cron\CronRunLog;
use App\Entity\CronJob;
use App\Repository\CronJobRepository;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

final class CronManagerTest extends TestCase
{
    public function testDbRowSharingACodeDeclaredJobNameIsNotListedTwice(): void
    {
        $staleRow = new CronJob('visitor_stats.prune', 'cp:visitor-stats:prune', '0 0 * * *');
        $customRow = new CronJob('backup.offsite', 'cp:backup:run', '0 1 * * *');

        $repository = $this->createMock(CronJobRepository::class);
        $repository->method('findAllOrdered')->willReturn([$staleRow, $customRow]);

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $manager = new CronManager(
            $repository,
            $this->createStub(ContainerInterface::class),
            new NullLogger(),
            projectDir: __DIR__,
            cronDefinitions: [[
                'jobName' => 'visitor_stats.prune',
                'schedule' => '15 3 * * *',
                'description' => 'Prune old visitor stats.',
                'sourceType' => 'attribute',
                'serviceId' => 'App\\VisitorStats',
                'method' => 'prune',
                'file' => null,
            ]],
            overrides: new CronOverrideStore($connection, new CronOverrideSchema($connection)),
            lock: new CronLock(__DIR__, new NullLogger()),
            runLog: new CronRunLog($connection),
        );

        $tasks = $manager->getTasks();
        $names = array_map(
            static fn ($task) => $task instanceof CronJob ? $task->getName() : $task->getJobName(),
            $tasks,
        );

        self::assertSame(['backup.offsite', 'visitor_stats.prune'], $names);
    }
}
