<?php

declare(strict_types=1);

namespace App\Core\SystemUpdate;

use App\Core\Update\UpdateRunner;
use App\Core\Update\UpdateStepResult;
use App\Core\Version\CoreUpdater;
use App\Core\Version\CpVersion;
use App\Core\Version\ReleaseChecker;
use App\Core\Version\Service\AtomicUpdateInstaller;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;

/**
 * The one way a CPalius installation updates itself.
 *
 *   Request 1 (old code)   download -> verify -> unpack to staging -> check every file -> maintenance on
 *                          -> write files atomically -> remove files the new release dropped -> purge caches
 *   Request 2 (NEW code)   migrations, update hooks, module upgrades, config import, cache rebuild
 *                          -> health check -> record the version -> maintenance off
 *
 * Why two requests: after the files are replaced, anything PHP loads comes from the new release while the
 * compiled container still describes the old one. Running migrations from that mixed process is how an
 * update "goes crazy". The second half therefore runs in a fresh process (browser call, cron, or the
 * cp:system-update:finish command) that boots the new code from a cleared cache.
 *
 * There is deliberately no backup step: every release is on GitHub, and the verified staging tree stays on
 * disk until the update has finished. A failure after files were written does not roll back, it can be
 * continued; every step is safe to run again.
 *
 * The feed, the signature check and the "is this newer" decision are ReleaseChecker's, unchanged: the
 * public key is built into the core and the feed is the public GitHub release, so a site owner configures
 * nothing.
 */
final class SystemUpdater
{
    private const DOWNLOAD_TIMEOUT = 600;
    private const MIN_ARCHIVE_BYTES = 65536;
    private const MAX_ARCHIVE_BYTES = 524288000;
    private const MIN_FREE_BYTES = 400 * 1048576;

    /** A tree without these is not CPalius, whatever the checksum says. */
    private const SIGNATURE_FILES = ['composer.json', 'public/index.php', 'cp-core/src/Kernel.php'];

    public function __construct(
        private readonly UpdateStore $store,
        private readonly ReleaseChecker $releases,
        private readonly CoreUpdater $core,
        private readonly AtomicUpdateInstaller $installer,
        private readonly UpdateRunner $runner,
        private readonly ReleaseTree $tree,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function store(): UpdateStore
    {
        return $this->store;
    }

    // ───────────────────────── before a run ─────────────────────────

    /**
     * @return list<array{label: string, ok: bool, detail: string, critical: bool}>
     */
    public function preflight(): array
    {
        $checks = [];
        $add = static function (string $label, bool $ok, string $detail = '', bool $critical = true) use (&$checks): void {
            $checks[] = ['label' => $label, 'ok' => $ok, 'detail' => $detail, 'critical' => $critical];
        };

        $add('php.zip', class_exists(\ZipArchive::class), 'extension=zip');
        $add('php.sodium', \function_exists('sodium_crypto_sign_verify_detached'), 'extension=sodium');
        $add('php.openssl', \extension_loaded('openssl'), 'extension=openssl');

        $unwritable = [];
        foreach (['', 'cp-core', 'cp-content', 'cp-includes', 'public'] as $dir) {
            $path = $this->projectDir.($dir === '' ? '' : '/'.$dir);
            if (is_dir($path) && !is_writable($path)) {
                $unwritable[] = $dir === '' ? '(root)' : $dir;
            }
        }
        $add('write', $unwritable === [], implode(', ', $unwritable));

        $free = @disk_free_space($this->projectDir);
        $add('disk', $free === false || $free > self::MIN_FREE_BYTES, $free === false ? '' : (int) round($free / 1048576).' MB');

        return $checks;
    }

    /**
     * Translation keys naming why the "update now" button must stay off. Empty means go.
     *
     * @return list<string>
     */
    public function blockers(): array
    {
        $state = $this->store->state();

        if (\in_array($state['status'], [UpdateStore::STATUS_AWAITING_FINISH, UpdateStore::STATUS_INTERRUPTED], true)) {
            return ['aacp.version.blocker.interrupted'];
        }

        if ($this->store->isRunning()) {
            return ['aacp.version.blocker.update_running'];
        }

        $blockers = $this->core->blockers();

        foreach ($this->preflight() as $check) {
            if (!$check['ok'] && $check['critical']) {
                $blockers[] = 'sysupdate.blocker.preflight';
                break;
            }
        }

        return array_values(array_unique($blockers));
    }

    // ───────────────────────── run: files ─────────────────────────

    /**
     * Takes the lock and opens a run. Pair with execute(), which releases it.
     *
     * @throws \RuntimeException with a translation key (or a plain message) when a run cannot start
     */
    public function begin(): void
    {
        $blockers = $this->blockers();

        if ($blockers !== []) {
            throw new \RuntimeException($blockers[0]);
        }

        if (!$this->store->acquireLock()) {
            throw new \RuntimeException('aacp.version.blocker.update_running');
        }

        $this->store->reset(CpVersion::VERSION);
    }

    /**
     * Phase A. The lock taken in begin() is released here, whatever happens.
     */
    public function execute(): void
    {
        $this->prepareProcess();
        $from = CpVersion::VERSION;
        $to = '';

        try {
            $this->store->clearWork();
            @mkdir($this->store->workDir().'/stage', 0755, true);

            $this->store->setState(['phase' => 'download']);
            $this->store->log('Checking the release feed…');
            $this->releases->refresh();

            if ($this->releases->securityError() !== null) {
                throw new \RuntimeException('The release signature was refused: '.$this->releases->securityError());
            }

            $release = $this->releases->status();

            if ($release === null || !$release['outdated']) {
                throw new \RuntimeException('The system is already up to date (v'.$from.').');
            }

            $to = $release['version'];
            $zipUrl = (string) $release['download_zip'];
            $sha256 = strtolower((string) $release['download_sha256']);

            if (!str_starts_with($zipUrl, 'https://') || preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
                throw new \RuntimeException('The release feed gave no verifiable package.');
            }

            $incompatible = $this->core->incompatibleExtensions($to);
            if ($incompatible !== []) {
                throw new \RuntimeException('These modules do not support v'.$to.' yet: '.implode(', ', $incompatible));
            }

            $this->store->setState(['to' => $to]);
            $plan = null;
            $patch = $release['patch'] ?? null;

            if (\is_array($patch)) {
                try {
                    $plan = $this->patchPlan($patch, $from, $to);
                } catch (\Throwable $e) {
                    $this->store->log('The patch package was not used ('.$e->getMessage().'); downloading the full package instead.');
                    $this->store->clearWork();
                    @mkdir($this->store->workDir().'/stage', 0755, true);
                }
            }

            $plan ??= $this->fullPlan($zipUrl, $sha256, $from, $to);

            $this->store->log(\count($plan['changed']).' file(s) will change, '.\count($plan['deleted']).' will be removed.');
            $this->store->writeJson($this->store->workDir().'/plan.json', $plan);

            $this->applyPlan();
            $this->store->releaseLock();
        } catch (\Throwable $e) {
            $this->fail($e, $from, $to);
            $this->store->releaseLock();
        }
    }

    /**
     * The incremental path: only the files that differ between the installed release and this one, plus the list of
     * files the release dropped. Every number in it is covered by the feed signature; anything that does not line
     * up throws, and the caller falls back to the full package.
     *
     * @param array{base: string, zip: string, sha256: string, removed: list<string>} $patch
     *
     * @return array<string, mixed>
     */
    private function patchPlan(array $patch, string $from, string $to): array
    {
        $installed = $this->store->installed();
        $known = \is_array($installed['files'] ?? null) ? $installed['files'] : [];

        if ($patch['base'] !== $from || ($installed['version'] ?? null) !== $from || $known === []) {
            throw new \RuntimeException('this installation is not on the exact release the patch starts from');
        }

        $archive = $this->store->workDir().'/patch.zip';
        $this->store->log('Downloading the patch v'.$from.' → v'.$to.'…');
        $size = $this->download($patch['zip'], $archive, 64);
        $this->store->log('Downloaded '.round($size / 1024, 1).' KB.');

        $this->store->setState(['phase' => 'verify']);
        $actual = hash_file('sha256', $archive);
        if (!\is_string($actual) || !hash_equals(strtolower($patch['sha256']), $actual)) {
            throw new \RuntimeException('patch checksum mismatch');
        }

        $this->store->setState(['phase' => 'stage']);
        $stageRoot = $this->tree->extract($archive, $this->store->workDir().'/stage', true);
        @unlink($archive);

        $files = $this->tree->hash($stageRoot);
        if (!isset($files['cp-core/src/Core/Version/CpVersion.php'])) {
            throw new \RuntimeException('the patch does not carry the version file');
        }

        // A file the patch replaces or removes must still be the one the last update wrote; a hand-edited file is
        // the full package's job to put right.
        foreach (array_merge(array_keys($files), $patch['removed']) as $relative) {
            $live = $this->projectDir.'/'.$relative;
            if (isset($known[$relative]) && is_file($live) && !hash_equals((string) $known[$relative], (string) hash_file('sha256', $live))) {
                throw new \RuntimeException($relative.' was changed on this site');
            }
        }

        [$changed, $created] = $this->tree->diff($stageRoot, $files);
        $this->tree->lint($stageRoot, $changed);

        $all = $files + $known;
        foreach ($patch['removed'] as $relative) {
            unset($all[$relative]);
        }
        ksort($all);

        $lock = $stageRoot.'/composer.lock';

        return [
            'from' => $from,
            'to' => $to,
            'stage_root' => $stageRoot,
            'changed' => $changed,
            'created' => $created,
            'deleted' => array_values(array_filter($patch['removed'], static fn (string $r): bool => !isset($files[$r]))),
            'all' => $all,
            'dependencies' => is_file($lock) ? DependencyInspector::changes($this->projectDir.'/composer.lock', $lock) : [],
            'incremental' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fullPlan(string $zipUrl, string $sha256, string $from, string $to): array
    {
        $archive = $this->store->workDir().'/release.zip';
        $this->store->log('Downloading v'.$to.'…');
        $size = $this->download($zipUrl, $archive);
        $this->store->log('Downloaded '.round($size / 1048576, 1).' MB.');

        $free = @disk_free_space($this->projectDir);
        if ($free !== false && $free < $size * 3 + 100 * 1048576) {
            throw new \RuntimeException('Not enough disk space.');
        }

        $this->store->setState(['phase' => 'verify']);
        $this->store->log('Checking the package checksum…');
        $actual = hash_file('sha256', $archive);
        if (!\is_string($actual) || !hash_equals($sha256, $actual)) {
            throw new \RuntimeException('Package checksum mismatch: the download is not what the signed release describes.');
        }

        $this->store->setState(['phase' => 'stage']);
        $this->store->log('Unpacking and checking every file…');
        $stageRoot = $this->tree->extract($archive, $this->store->workDir().'/stage');
        @unlink($archive);

        foreach (self::SIGNATURE_FILES as $required) {
            if (!is_file($stageRoot.'/'.$required)) {
                throw new \RuntimeException('The package is missing '.$required.'; this is not a CPalius release.');
            }
        }

        $all = $this->tree->hash($stageRoot);
        [$changed, $created] = $this->tree->diff($stageRoot, $all);
        $this->tree->lint($stageRoot, $changed);

        return [
            'from' => $from,
            'to' => $to,
            'stage_root' => $stageRoot,
            'changed' => $changed,
            'created' => $created,
            'deleted' => $this->tree->obsolete($all, (array) ($this->store->installed()['files'] ?? [])),
            'all' => $all,
            'dependencies' => DependencyInspector::changes($this->projectDir.'/composer.lock', $stageRoot.'/composer.lock'),
        ];
    }

    /**
     * Writes the planned files and removes the dropped ones. Safe to run twice.
     */
    private function applyPlan(): void
    {
        $plan = $this->plan();

        $this->store->setState(['phase' => 'apply', 'files_applied' => true]);
        $this->store->maintenanceOn();
        $this->store->log('Writing files…');

        // composer.json is written last of the "tree" files only by sort order accident; what matters is that
        // CpVersion.php goes after everything else, so a half-written tree never reports the new version.
        $changed = $plan['changed'];
        usort($changed, static fn (string $a, string $b): int => (str_ends_with($a, 'Version/CpVersion.php') <=> str_ends_with($b, 'Version/CpVersion.php')));

        $written = $this->installer->installAtomically($plan['stage_root'], $changed);

        foreach ($plan['deleted'] as $relative) {
            @unlink($this->projectDir.'/'.$relative);
        }

        $this->installer->purgeCaches();

        if (\function_exists('opcache_reset')) {
            @opcache_reset();
        }

        $this->store->log($written.' file(s) written. Waiting for the new code to finish the update.');
        $this->store->setState([
            'status' => UpdateStore::STATUS_AWAITING_FINISH,
            'phase' => 'finish',
            'message' => 'Files are in place; finishing with the new code.',
        ]);
    }

    // ───────────────────────── run: finish ─────────────────────────

    /**
     * Phase B, in a process that runs the NEW code.
     */
    public function finish(): void
    {
        $state = $this->store->state();

        if (!\in_array($state['status'], [UpdateStore::STATUS_AWAITING_FINISH, UpdateStore::STATUS_INTERRUPTED], true) || empty($state['files_applied'])) {
            throw new \RuntimeException('There is no update waiting to be finished.');
        }

        if (!$this->store->acquireLock()) {
            throw new \RuntimeException('aacp.version.blocker.update_running');
        }

        $this->prepareProcess();
        $from = (string) $state['from'];
        $to = (string) $state['to'];

        try {
            $this->store->setState(['status' => UpdateStore::STATUS_RUNNING, 'phase' => 'migrate', 'error' => null]);
            $this->store->maintenanceOn();

            $plan = $this->planOrNull();
            $core = ($plan['kind'] ?? 'core') === 'core';

            if ($core && CpVersion::VERSION !== $to) {
                throw new \RuntimeException('The files on disk report v'.CpVersion::VERSION.' but v'.$to.' was installed. Try again; if it persists the package was not written completely.');
            }

            $this->store->log('Updating the database and modules…');
            $results = $this->runner->run();
            $failed = array_values(array_filter($results, static fn (UpdateStepResult $r): bool => $r->isFailure()));

            if ($failed !== []) {
                throw new \RuntimeException('Update step failed: '.$failed[0]->step.' — '.$failed[0]->summary);
            }

            $this->store->setState(['phase' => 'check']);
            $this->store->log('Health check…');
            if ($plan !== null) {
                foreach ($plan['changed'] as $relative) {
                    $live = $this->projectDir.'/'.$relative;
                    if (!is_file($live) || !hash_equals((string) $plan['all'][$relative], (string) hash_file('sha256', $live))) {
                        throw new \RuntimeException('A file was not written as expected: '.$relative);
                    }
                }

                if ($core) {
                    $this->store->writeInstalled($to, $plan['all']);
                }
            }

            $this->store->addHistory($from, $to, 'success', 'Update completed.', [
                'kind' => $core ? 'core' : 'extensions',
                'files' => $plan === null ? 0 : \count($plan['changed']),
                'dependencies' => $plan['dependencies'] ?? [],
            ]);
            $this->store->clearWork();
            $this->store->maintenanceOff();
            $this->store->setState(['status' => UpdateStore::STATUS_SUCCESS, 'phase' => 'done', 'message' => $core ? 'Updated to v'.$to.'.' : 'Updated: '.$to]);
            $this->store->log($core ? 'Done: v'.$from.' → v'.$to : 'Done: '.$to);
        } catch (\Throwable $e) {
            // Files are already in place, so this is a pause, not a rollback: the site stays under maintenance
            // and the administrator can continue once the cause is fixed.
            $this->store->log('ERROR: '.$e->getMessage());
            $this->store->setState(['status' => UpdateStore::STATUS_INTERRUPTED, 'error' => $e->getMessage(), 'message' => $e->getMessage()]);
            $this->store->addHistory($from, $to, 'failed', $e->getMessage());
        } finally {
            $this->store->releaseLock();
        }
    }

    /**
     * Continues a run that stopped while files were being written.
     */
    public function resume(): void
    {
        $state = $this->store->state();

        if ($state['status'] !== UpdateStore::STATUS_INTERRUPTED) {
            throw new \RuntimeException('Nothing to continue.');
        }

        // Died while writing: write again from the verified staging tree, then finish.
        if ($state['phase'] === 'apply' && $this->planOrNull() !== null && is_dir($this->planOrNull()['stage_root'] ?? '')) {
            if (!$this->store->acquireLock()) {
                throw new \RuntimeException('aacp.version.blocker.update_running');
            }

            try {
                $this->prepareProcess();
                $this->applyPlan();
            } catch (\Throwable $e) {
                $this->store->setState(['status' => UpdateStore::STATUS_INTERRUPTED, 'error' => $e->getMessage(), 'message' => $e->getMessage()]);
                throw $e;
            } finally {
                $this->store->releaseLock();
            }
        }

        $this->finish();
    }

    // ───────────────────────── database only ─────────────────────────

    /**
     * @return int pending steps (the cache step always reports work and is not counted)
     */
    public function pendingDatabaseSteps(): int
    {
        $count = 0;

        foreach ($this->runner->run(dryRun: true) as $result) {
            if ($result->step !== UpdateRunner::STEP_CACHE && $result->changedAnything()) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * "Update the database" button: migrations, hooks, module upgrades and config, no file changes.
     *
     * @return list<UpdateStepResult>
     */
    public function updateDatabase(): array
    {
        if (!$this->store->acquireLock()) {
            throw new \RuntimeException('aacp.version.blocker.update_running');
        }

        $this->prepareProcess();
        $version = CpVersion::VERSION;

        try {
            $this->store->reset($version);
            $this->store->setState(['to' => $version, 'phase' => 'migrate']);
            $this->store->maintenanceOn();
            $this->store->log('Updating the database and modules…');
            $results = $this->runner->run();

            foreach ($results as $result) {
                if ($result->isFailure()) {
                    throw new \RuntimeException('Update step failed: '.$result->step.' — '.$result->summary);
                }
            }

            $this->store->addHistory($version, $version, 'success', 'Database updated.');
            $this->store->maintenanceOff();
            $this->store->setState(['status' => UpdateStore::STATUS_SUCCESS, 'phase' => 'done', 'message' => 'Database updated.']);

            return $results;
        } catch (\Throwable $e) {
            $this->store->log('ERROR: '.$e->getMessage());
            $this->store->addHistory($version, $version, 'failed', $e->getMessage());
            $this->store->maintenanceOff();
            $this->store->setState(['status' => UpdateStore::STATUS_FAILED, 'error' => $e->getMessage(), 'message' => $e->getMessage()]);

            throw $e;
        } finally {
            $this->store->releaseLock();
        }
    }

    // ───────────────────────── internals ─────────────────────────

    private function prepareProcess(): void
    {
        @ignore_user_abort(true);
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
    }

    private function fail(\Throwable $e, string $from, string $to): void
    {
        $state = $this->store->state();
        $this->store->log('ERROR: '.$e->getMessage());

        if (!empty($state['files_applied'])) {
            // Writing had begun: keep the staging tree and the 503, offer "Continue".
            $this->store->setState(['status' => UpdateStore::STATUS_INTERRUPTED, 'error' => $e->getMessage(), 'message' => $e->getMessage()]);
        } else {
            $this->store->clearWork();
            $this->store->maintenanceOff();
            $this->store->setState(['status' => UpdateStore::STATUS_FAILED, 'error' => $e->getMessage(), 'message' => $e->getMessage()]);
        }

        $this->store->addHistory($from, $to, 'failed', $e->getMessage());
    }

    /**
     * @return array{from: string, to: string, stage_root: string, changed: list<string>, created: list<string>, deleted: list<string>, all: array<string, string>, dependencies: list<array<string, string>>}
     */
    private function plan(): array
    {
        return $this->planOrNull() ?? throw new \RuntimeException('The staged update is gone; start the update again.');
    }

    /**
     * @return array{from: string, to: string, stage_root: string, changed: list<string>, created: list<string>, deleted: list<string>, all: array<string, string>, dependencies: list<array<string, string>>}|null
     */
    private function planOrNull(): ?array
    {
        $plan = $this->store->readJson($this->store->workDir().'/plan.json');

        return isset($plan['changed'], $plan['all'], $plan['stage_root']) ? $plan : null;
    }

    private function download(string $url, string $target, int $minBytes = self::MIN_ARCHIVE_BYTES): int
    {
        $client = HttpClient::create([
            'timeout' => 60,
            'max_duration' => self::DOWNLOAD_TIMEOUT,
            'headers' => ['User-Agent' => 'CPalius/'.CpVersion::VERSION.' (+https://www.cpalius.com)'],
        ]);

        for ($attempt = 1; ; ++$attempt) {
            try {
                $response = $client->request('GET', $url);

                if ($response->getStatusCode() !== 200) {
                    throw new \RuntimeException('Download failed: HTTP '.$response->getStatusCode());
                }

                $total = (int) ($response->getHeaders()['content-length'][0] ?? 0);
                $handle = fopen($target, 'wb');

                if ($handle === false) {
                    throw new \RuntimeException('Cannot write '.$target);
                }

                $written = 0;
                $lastReport = 0.0;

                try {
                    foreach ($client->stream($response) as $chunk) {
                        $written += fwrite($handle, $chunk->getContent()) ?: 0;

                        if ($written > self::MAX_ARCHIVE_BYTES) {
                            throw new \RuntimeException('The package exceeds the size limit.');
                        }

                        if ($total > 0 && microtime(true) - $lastReport > 1.0) {
                            $lastReport = microtime(true);
                            $this->store->setState(['progress' => 5 + (int) round(25 * $written / $total)]);
                        }
                    }
                } finally {
                    fclose($handle);
                }

                if ($written < $minBytes) {
                    throw new \RuntimeException('The package is implausibly small ('.$written.' bytes).');
                }

                return $written;
            } catch (\Throwable $e) {
                if ($attempt >= 3) {
                    throw $e;
                }

                $this->store->log('Download failed, retrying ('.$attempt.'/3): '.$e->getMessage());
                sleep(2);
            }
        }
    }
}
