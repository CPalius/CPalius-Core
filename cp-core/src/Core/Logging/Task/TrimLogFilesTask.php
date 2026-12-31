<?php

declare(strict_types=1);

namespace App\Core\Logging\Task;

use App\Core\Cron\Attribute\CpCronJob;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps every file under var/log to the last 30 days and at most 25 MB, oldest lines first out.
 * One place for all writers (Monolog, quarantine, updater, modules), so a new log needs no code here.
 * Rewrites in place: the file keeps its owner and permissions when cron and web run as different users.
 */
final class TrimLogFilesTask
{
    private const DAYS = 30;
    private const MAX_BYTES = 25 * 1024 * 1024;

    public function __construct(
        #[Autowire('%kernel.logs_dir%')]
        private readonly string $logDir,
        private readonly int $maxBytes = self::MAX_BYTES,
    ) {
    }

    #[CpCronJob(schedule: '*/10 * * * *', name: 'logging.trim_files', description: 'Keep log files to 30 days and 25 MB each')]
    public function execute(): string
    {
        clearstatcache();
        $cutoff = time() - self::DAYS * 86400;
        $trimmed = 0;
        $deleted = 0;

        foreach (glob($this->logDir.'/*.log') ?: [] as $file) {
            if ((int) @filemtime($file) < $cutoff) {
                $deleted += @unlink($file) ? 1 : 0;
            } else {
                $trimmed += $this->trim($file, $cutoff) ? 1 : 0;
            }
        }

        return sprintf('Log files: %d trimmed, %d deleted.', $trimmed, $deleted);
    }

    private function trim(string $file, int $cutoff): bool
    {
        $handle = @fopen($file, 'r+b');
        if ($handle === false) {
            return false;
        }

        try {
            if (!flock($handle, \LOCK_EX)) {
                return false;
            }
            $size = (int) fstat($handle)['size'];
            $oldest = $this->timeOf((string) fgets($handle));
            $tooBig = $size > $this->maxBytes;
            // A day of slack so an old first line does not rewrite the file on every run.
            if (!$tooBig && ($oldest === null || $oldest >= $cutoff - 86400)) {
                return false;
            }

            // Too big: cut to 80% so the next few lines do not trigger another rewrite.
            $from = $tooBig ? $size - intdiv($this->maxBytes * 4, 5) : 0;
            fseek($handle, $from);
            if ($from > 0) {
                fgets($handle); // the rest of a cut line
            }

            $keep = fopen('php://temp', 'w+b');
            $fresh = false;
            while (($line = fgets($handle)) !== false) {
                // Lines are in time order; undated ones (stack traces) go with the line above them.
                if (!$fresh) {
                    $time = $this->timeOf($line);
                    $fresh = $time !== null ? $time >= $cutoff : $oldest === null;
                }
                if ($fresh) {
                    fwrite($keep, $line);
                }
            }

            ftruncate($handle, 0);
            rewind($handle);
            rewind($keep);
            stream_copy_to_stream($keep, $handle);
            fclose($keep);

            return true;
        } finally {
            fclose($handle);
        }
    }

    /** Both formats in use: "[2026-01-31 10:00:00] ..." and Monolog JSON with "datetime". */
    private function timeOf(string $line): ?int
    {
        if (preg_match('/^\[(\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d)|"datetime":"(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)/', $line, $m) !== 1) {
            return null;
        }
        $time = strtotime(($m[2] ?? '') !== '' ? $m[2] : $m[1]);

        return $time === false ? null : $time;
    }
}
