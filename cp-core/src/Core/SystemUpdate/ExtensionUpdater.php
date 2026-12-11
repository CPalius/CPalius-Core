<?php

declare(strict_types=1);

namespace App\Core\SystemUpdate;

use App\Core\Cache\CacheRebuildManager;
use App\Core\Extension\ExtensionCatalogue;
use App\Core\Extension\ExtensionInstaller;
use App\Core\Module\ContainerPreflight;
use App\Core\Module\ModuleManifest;
use App\Core\Module\ModuleQuarantineStore;
use App\Core\Version\Service\AtomicUpdateInstaller;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Module and theme updates on the same rails as the core: one lock, one maintenance flag, one progress record,
 * one history. Add-ons are not handled here: they are interpreted files, may ask for new permissions that only
 * a person can approve, and stay on the store screen.
 *
 *   Request 1  download + verify + unpack EVERY selected package first (nothing live is touched until all of
 *              them check out), write the files, and for an active module compile the whole container once in
 *              a throwaway cache. A module that does not build is put back from a copy kept for this run only;
 *              that copy is deleted when the run ends, it is not a backup.
 *   Request 2  only when an active module changed: migrations, update hooks, module upgrades (SystemUpdater::finish).
 *
 * The package checks (signed catalogue hash, extension contract, compatibility) are ExtensionInstaller::fetch's.
 */
final class ExtensionUpdater
{
    public function __construct(
        private readonly UpdateStore $store,
        private readonly ExtensionCatalogue $catalogue,
        private readonly ExtensionInstaller $installer,
        private readonly AtomicUpdateInstaller $atomic,
        private readonly ContainerPreflight $preflight,
        private readonly ModuleQuarantineStore $blocks,
        private readonly CacheRebuildManager $cache,
        private readonly ReleaseTree $tree,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * Modules and themes with a newer catalogue version.
     *
     * @return list<array{type: string, name: string, title: string, installed: string, latest: string, active: bool, compatible: bool, problems: list<string>}>
     */
    public function pending(): array
    {
        $out = [];

        foreach (['modules', 'themes'] as $type) {
            foreach ($this->catalogue->entries($type) as $entry) {
                if ($entry['status'] !== 'update' || !($entry['free'] ?? true)) {
                    continue;
                }

                $out[] = [
                    'type' => $type,
                    'name' => (string) $entry['name'],
                    'title' => (string) $entry['title'],
                    'installed' => (string) $entry['installed'],
                    'latest' => (string) $entry['latest'],
                    'active' => $type === 'modules' && ($entry['state'] ?? '') === 'active',
                    'compatible' => (bool) $entry['compatible'],
                    'problems' => array_values(array_map('strval', (array) $entry['problems'])),
                ];
            }
        }

        return $out;
    }

    /**
     * Opens a run for the chosen extensions ("type:name"), or for every pending one when none are chosen.
     * Pair with execute(), which releases the lock.
     *
     * @param list<string> $selected
     */
    public function begin(array $selected): void
    {
        $state = $this->store->state();

        if (\in_array($state['status'], [UpdateStore::STATUS_AWAITING_FINISH, UpdateStore::STATUS_INTERRUPTED], true)) {
            throw new \RuntimeException('aacp.version.blocker.interrupted');
        }

        if (!$this->store->acquireLock()) {
            throw new \RuntimeException('aacp.version.blocker.update_running');
        }

        try {
            $items = array_values(array_filter(
                $this->pending(),
                static fn (array $p): bool => $p['compatible'] && ($selected === [] || \in_array($p['type'].':'.$p['name'], $selected, true)),
            ));

            if ($items === []) {
                throw new \RuntimeException('sysupdate.ext.none');
            }

            $this->store->reset('');
            $this->store->setState([
                'kind' => 'extensions',
                'to' => implode(', ', array_map(static fn (array $i): string => $i['name'].' '.$i['latest'], $items)),
                'items' => array_map(static fn (array $i): array => ['type' => $i['type'], 'name' => $i['name'], 'active' => $i['active']], $items),
            ]);
        } catch (\Throwable $e) {
            $this->store->releaseLock();

            throw $e;
        }
    }

    public function execute(): void
    {
        @ignore_user_abort(true);
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $fs = new Filesystem();
        $label = (string) $this->store->state()['to'];
        $temp = [];

        try {
            $this->store->clearWork();
            $stage = $this->store->workDir().'/stage';
            $fs->mkdir($stage);

            $this->store->setState(['phase' => 'download']);
            $this->catalogue->refreshIfStale();
            $items = [];

            foreach ((array) $this->store->state()['items'] as $item) {
                $this->store->log('Downloading '.$item['name'].'…');
                $fetched = $this->installer->fetch((string) $item['type'], (string) $item['name']);
                $temp[] = $fetched['work'];
                $fetched['active'] = (bool) $item['active'];
                $items[] = $fetched;
            }

            $this->store->setState(['phase' => 'verify']);
            $this->store->log('Checking every file…');

            $changed = [];
            $oldFiles = [];
            $all = [];

            foreach ($items as $i => $item) {
                $fs->mirror($item['source'], $stage.'/'.$item['relative']);
                $new = $this->files($stage, $item['relative']);
                $this->tree->lint($stage, $new);
                $existing = $this->files($this->projectDir, $item['relative']);
                $oldFiles = array_merge($oldFiles, $existing);
                $items[$i]['stale'] = array_values(array_diff($existing, $new));
                $items[$i]['isUpdate'] = $existing !== [];

                foreach ($new as $path) {
                    $changed[] = $path;
                    $all[$path] = (string) hash_file('sha256', $stage.'/'.$path);
                }
            }

            $this->store->setState(['phase' => 'stage']);
            $this->store->writeJson($this->store->workDir().'/plan.json', [
                'kind' => 'extensions',
                'from' => '',
                'to' => $label,
                'stage_root' => $stage,
                'changed' => $changed,
                'created' => [],
                'deleted' => [],
                'all' => $all,
                'dependencies' => [],
                'items' => array_map(static fn (array $i): array => ['type' => $i['type'], 'name' => $i['name'], 'version' => $i['version'], 'active' => $i['active']], $items),
            ]);

            $this->apply($items, $stage, $changed, $oldFiles);
        } catch (\Throwable $e) {
            $this->fail($e, $label);
        } finally {
            foreach ($temp as $dir) {
                $fs->remove($dir);
            }
            $fs->remove($this->store->workDir().'/old');
            $this->store->releaseLock();
        }
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param list<string>               $changed
     * @param list<string>               $oldFiles
     */
    private function apply(array $items, string $stage, array $changed, array $oldFiles): void
    {
        $fs = new Filesystem();
        $anyActive = (bool) array_filter($items, static fn (array $i): bool => $i['active']);

        $this->store->setState(['phase' => 'apply']);

        if ($anyActive) {
            $this->store->maintenanceOn();
        }

        // Kept for this run only, so a module that does not build can be put back instead of taking the site down.
        $old = $this->store->workDir().'/old';
        foreach ($oldFiles as $path) {
            $fs->copy($this->projectDir.'/'.$path, $old.'/'.$path, true);
        }

        $reblock = [];
        foreach ($items as $item) {
            if ($item['type'] !== 'modules' || !$item['isUpdate']) {
                continue;
            }
            $class = ModuleManifest::fromDirectory($this->projectDir.'/'.$item['relative'])?->bundle;
            if ($class !== null && $this->blocks->isBlocked($class)) {
                $reblock[$class] = (string) $this->blocks->reason($class);
                $this->blocks->release($class); // judged on the new files, not on the old verdict
            }
        }

        $this->store->setState(['files_applied' => true]);
        $this->store->log('Writing files…');
        $written = $this->atomic->installAtomically($stage, $changed);

        foreach ($items as $item) {
            foreach ($item['stale'] as $path) {
                @unlink($this->projectDir.'/'.$path);
            }
        }

        if ($anyActive || $reblock !== []) {
            $this->store->log('Checking that the site still builds…');
            $check = $this->preflight->check();

            if (!$check['ok']) {
                // Put the previous files back, then report. The site never ran on the broken version.
                foreach ($changed as $path) {
                    if (!is_file($old.'/'.$path)) {
                        @unlink($this->projectDir.'/'.$path);
                    }
                }
                $this->atomic->installAtomically($old, $oldFiles);

                foreach ($reblock as $class => $reason) {
                    $this->blocks->block($class, $reason);
                }

                $this->store->setState(['files_applied' => false]);

                throw new \RuntimeException('The new version does not build with this installation and was not kept: '.ContainerPreflight::summarize($check['output']));
            }
        }

        $this->cache->afterCodeUpdate();

        if (\function_exists('opcache_reset')) {
            @opcache_reset();
        }

        $this->store->log($written.' file(s) written.');

        if ($anyActive) {
            $this->store->setState(['status' => UpdateStore::STATUS_AWAITING_FINISH, 'phase' => 'finish', 'message' => 'Files are in place; finishing with the new code.']);

            return;
        }

        $this->store->addHistory('', (string) $this->store->state()['to'], 'success', 'Update completed.', ['kind' => 'extensions', 'files' => \count($changed)]);
        $this->store->clearWork();
        $this->store->setState(['status' => UpdateStore::STATUS_SUCCESS, 'phase' => 'done', 'message' => 'Updated: '.$this->store->state()['to']]);
    }

    private function fail(\Throwable $e, string $label): void
    {
        $this->store->log('ERROR: '.$e->getMessage());

        if (!empty($this->store->state()['files_applied'])) {
            $this->store->setState(['status' => UpdateStore::STATUS_INTERRUPTED, 'error' => $e->getMessage(), 'message' => $e->getMessage()]);
        } else {
            $this->store->clearWork();
            $this->store->maintenanceOff();
            $this->store->setState(['status' => UpdateStore::STATUS_FAILED, 'error' => $e->getMessage(), 'message' => $e->getMessage()]);
        }

        $this->store->addHistory('', $label, 'failed', $e->getMessage(), ['kind' => 'extensions']);
    }

    /**
     * @return list<string> paths relative to $base
     */
    private function files(string $base, string $relative): array
    {
        $root = $base.'/'.$relative;

        if (!is_dir($root)) {
            return [];
        }

        $files = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if ($item->isFile() && !$item->isLink()) {
                $files[] = $relative.'/'.ltrim(str_replace('\\', '/', substr($item->getPathname(), \strlen($root))), '/');
            }
        }

        sort($files);

        return $files;
    }
}
