<?php

declare(strict_types=1);

namespace App\Core\Cron;

use Doctrine\DBAL\Connection;

/**
 * Last run of every code job (cp_cron_last_runs). Code jobs used to keep no history at all, so the AACP list said
 * "never run" for jobs that ran every minute, and the dispatcher had nothing to catch up from after a missed tick.
 *
 * Created lazily like cp_cron_overrides: this ships as a file patch, and a site without DDL rights simply keeps no
 * history (the dispatcher then falls back to "due this minute").
 */
final class CronRunLog
{
    /** @var array<string, array{at: \DateTimeImmutable, ok: bool, message: string}>|null */
    private ?array $memo = null;
    private bool $ensured = false;

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return array<string, array{at: \DateTimeImmutable, ok: bool, message: string}> */
    public function all(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        try {
            $rows = $this->connection->fetchAllAssociative('SELECT job_name, last_run_at, success, message FROM cp_cron_last_runs');
        } catch (\Throwable) {
            $this->ensure();

            return $this->memo = [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['job_name']] = ['at' => new \DateTimeImmutable((string) $r['last_run_at']), 'ok' => (bool) $r['success'], 'message' => (string) $r['message']];
        }

        return $this->memo = $out;
    }

    public function record(string $jobName, bool $success, string $message, ?\DateTimeImmutable $at = null): void
    {
        if (!$this->ensure()) {
            return;
        }
        try {
            $this->connection->executeStatement(
                'INSERT INTO cp_cron_last_runs (job_name, last_run_at, success, message) VALUES (:j, :at, :ok, :m)
                 ON DUPLICATE KEY UPDATE last_run_at = :at, success = :ok, message = :m',
                ['j' => $jobName, 'at' => ($at ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'ok' => $success ? 1 : 0, 'm' => mb_substr($message, 0, 250)],
            );
            $this->memo = null;
        } catch (\Throwable) {
            // History is a convenience; never fail the job because it could not be written.
        }
    }

    private function ensure(): bool
    {
        if ($this->ensured) {
            return true;
        }
        try {
            $this->connection->executeStatement('CREATE TABLE IF NOT EXISTS cp_cron_last_runs (
                job_name VARCHAR(190) NOT NULL,
                last_run_at DATETIME NOT NULL,
                success TINYINT(1) NOT NULL DEFAULT 1,
                message VARCHAR(255) NOT NULL DEFAULT \'\',
                PRIMARY KEY (job_name)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

            return $this->ensured = true;
        } catch (\Throwable) {
            return false;
        }
    }
}
