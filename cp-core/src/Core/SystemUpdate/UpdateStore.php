<?php

declare(strict_types=1);

namespace App\Core\SystemUpdate;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Everything the system updater remembers, in plain files under cp-core/var/system-update/.
 *
 * Files rather than the database on purpose: an update replaces the code and then changes the schema, so the
 * record of "what is happening right now" must not depend on either being in a consistent state. This class
 * has no framework dependency besides the one attribute, so UpdateGate can load it before the autoloader
 * exists and answer a request while the tree is half written.
 *
 *   state.json      status / phase / progress / log of the run in progress or the last one
 *   history.json    the last 50 runs
 *   installed.json  path => sha256 of every file the last successful update wrote (drives deletions)
 *   update.lock     flock()ed by the worker; the lock dies with the process, so "locked" means "alive"
 *   maintenance.flag  present while visitors are held back with a 503
 *   work/           download + staging, kept while an update can still be resumed
 */
final class UpdateStore
{
    public const STATUS_IDLE = 'idle';
    public const STATUS_RUNNING = 'running';
    /** Files are in place; the new code still has to run migrations. Needs a fresh process. */
    public const STATUS_AWAITING_FINISH = 'awaiting_finish';
    /** The worker died after it had started writing. Resumable: the staging tree is still there. */
    public const STATUS_INTERRUPTED = 'interrupted';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    /** Phases that run before a single live file is touched. */
    public const SAFE_PHASES = ['init', 'download', 'verify', 'stage'];

    public const PHASE_PROGRESS = [
        'init' => 2,
        'download' => 15,
        'verify' => 35,
        'stage' => 45,
        'apply' => 60,
        'finish' => 75,
        'migrate' => 85,
        'check' => 95,
        'done' => 100,
    ];

    private const KEEP_HISTORY = 50;
    private const KEEP_LOG = 120;

    /** @var resource|null */
    private $lockHandle;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function projectDir(): string
    {
        return $this->projectDir;
    }

    public function dir(string $sub = ''): string
    {
        $base = $this->projectDir.'/cp-core/var/system-update';

        if (!is_dir($base)) {
            @mkdir($base, 0755, true);
            @file_put_contents($base.'/.htaccess', "Require all denied\n");
        }

        return $sub === '' ? $base : $base.'/'.$sub;
    }

    // ───────────────────────── state ─────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return $this->readJson($this->dir('state.json')) + [
            'status' => self::STATUS_IDLE,
            'phase' => '',
            'progress' => 0,
            'message' => '',
            'log' => [],
            'from' => null,
            'to' => null,
            'error' => null,
            'files_applied' => false,
        ];
    }

    /**
     * @param array<string, mixed> $patch
     */
    public function setState(array $patch): void
    {
        if (isset($patch['phase']) && !isset($patch['progress'])) {
            $patch['progress'] = self::PHASE_PROGRESS[$patch['phase']] ?? 0;
        }

        $patch['updated_at'] = date('Y-m-d H:i:s');
        $this->writeJson($this->dir('state.json'), $patch + $this->state());
    }

    public function reset(string $from): void
    {
        $this->writeJson($this->dir('state.json'), [
            'status' => self::STATUS_RUNNING,
            'phase' => 'init',
            'progress' => self::PHASE_PROGRESS['init'],
            'message' => '',
            'log' => [],
            'from' => $from,
            'to' => null,
            'error' => null,
            'files_applied' => false,
            'started_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function log(string $message): void
    {
        $state = $this->state();
        $state['log'][] = date('H:i:s').' '.$message;
        $this->setState(['log' => \array_slice($state['log'], -self::KEEP_LOG), 'message' => $message]);

        $logDir = $this->projectDir.'/cp-core/var/log';
        if (is_dir($logDir) || @mkdir($logDir, 0755, true)) {
            @file_put_contents($logDir.'/system-update.log', '['.date('Y-m-d H:i:s').'] '.$message.\PHP_EOL, \FILE_APPEND | \LOCK_EX);
        }
    }

    // ───────────────────────── history / installed ─────────────────────────

    /**
     * @return list<array<string, mixed>> newest first
     */
    public function history(): array
    {
        return array_reverse(array_values($this->readJson($this->dir('history.json'))));
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function addHistory(string $from, string $to, string $status, string $message, array $extra = []): void
    {
        $all = array_values($this->readJson($this->dir('history.json')));
        $all[] = ['at' => date('Y-m-d H:i:s'), 'from' => $from, 'to' => $to, 'status' => $status, 'message' => $message] + $extra;
        $this->writeJson($this->dir('history.json'), \array_slice($all, -self::KEEP_HISTORY));
    }

    /**
     * @return array{version?: string, files?: array<string, string>, installed_at?: string}
     */
    public function installed(): array
    {
        return $this->readJson($this->dir('installed.json'));
    }

    /**
     * @param array<string, string> $files
     */
    public function writeInstalled(string $version, array $files): void
    {
        $this->writeJson($this->dir('installed.json'), ['version' => $version, 'files' => $files, 'installed_at' => date('c')]);
    }

    // ───────────────────────── lock / maintenance ─────────────────────────

    public function acquireLock(): bool
    {
        $handle = @fopen($this->dir('update.lock'), 'c');

        if ($handle === false || !flock($handle, \LOCK_EX | \LOCK_NB)) {
            if (\is_resource($handle)) {
                fclose($handle);
            }

            return false;
        }

        $this->lockHandle = $handle;

        return true;
    }

    public function releaseLock(): void
    {
        if (\is_resource($this->lockHandle)) {
            flock($this->lockHandle, \LOCK_UN);
            fclose($this->lockHandle);
        }

        $this->lockHandle = null;
    }

    public function holdsLock(): bool
    {
        return \is_resource($this->lockHandle);
    }

    /** True while another live process owns the update. */
    public function isRunning(): bool
    {
        if ($this->holdsLock()) {
            return false;
        }

        if (!$this->acquireLock()) {
            return true;
        }

        $this->releaseLock();

        return false;
    }

    public function maintenanceOn(): void
    {
        file_put_contents($this->dir('maintenance.flag'), date('c'));
    }

    public function maintenanceOff(): void
    {
        @unlink($this->dir('maintenance.flag'));
    }

    public function maintenanceActive(): bool
    {
        return is_file($this->projectDir.'/cp-core/var/system-update/maintenance.flag');
    }

    public function workDir(): string
    {
        return $this->dir('work');
    }

    public function clearWork(): void
    {
        $this->removeTree($this->projectDir.'/cp-core/var/system-update/work');
    }

    public function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }

    // ───────────────────────── json ─────────────────────────

    /**
     * @return array<mixed>
     */
    public function readJson(string $file): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return \is_array($data) ? $data : [];
    }

    /**
     * @param array<mixed> $data
     */
    public function writeJson(string $file, array $data): void
    {
        $tmp = $file.'.tmp';
        file_put_contents($tmp, json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT), \LOCK_EX);
        rename($tmp, $file);
    }
}
