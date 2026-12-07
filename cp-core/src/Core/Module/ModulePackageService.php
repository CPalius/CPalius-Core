<?php

declare(strict_types=1);

namespace App\Core\Module;

use App\Core\Addon\AddonRegistry;
use App\Core\Malware\MalwareGuard;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * WordPress-style package lifecycle: ZIP in, folder out, optional overwrite.
 * Never writes into cp-core; modules live only under cp-content/modules.
 */
final class ModulePackageService
{
    private const MAX_BYTES = 32 * 1024 * 1024;

    public function __construct(
        private readonly string $modulesDir,
        private readonly ModuleActivator $moduleActivator,
        private readonly ?MalwareGuard $malwareGuard = null,
        private readonly ?ContainerPreflight $preflight = null,
        private readonly ?ActiveModulesFileWriter $activeModules = null,
        private readonly ?AddonRegistry $addons = null,
        private readonly ?ModuleLifecycleManager $lifecycle = null,
    ) {
    }

    /**
     * @return array{success: bool, message: string, dirName: ?string, problems?: list<string>}
     */
    public function installFromUpload(UploadedFile $file, bool $overwrite = false): array
    {
        if (!$file->isValid()) {
            return ['success' => false, 'message' => 'The uploaded file is not valid.', 'dirName' => null];
        }

        if ($file->getSize() !== false && $file->getSize() > self::MAX_BYTES) {
            return ['success' => false, 'message' => 'Module ZIP must be 32 MB or smaller.', 'dirName' => null];
        }

        $original = strtolower((string) $file->getClientOriginalName());
        if (!str_ends_with($original, '.zip')) {
            return ['success' => false, 'message' => 'Only .zip module packages are accepted.', 'dirName' => null];
        }

        $tmpZip = $file->getPathname();
        $extractDir = sys_get_temp_dir().'/cpalius-module-'.bin2hex(random_bytes(8));

        try {
            $unpacked = $this->extractZip($tmpZip, $extractDir);
            if (!$unpacked['success']) {
                return ['success' => false, 'message' => $unpacked['message'], 'dirName' => null, 'problems' => $unpacked['problems'] ?? []];
            }

            $sourceDir = $unpacked['moduleDir'];
            $dirName = $unpacked['dirName'];
            $targetDir = rtrim($this->modulesDir, '/\\').'/'.$dirName;

            $problems = ModulePackageContract::problems($sourceDir);
            if ($problems === [] && $this->malwareGuard !== null) {
                $problems = MalwareGuard::describe($this->malwareGuard->blockingFindingsForDirectory($sourceDir, 'module_upload'));
            }
            if ($problems !== []) {
                return [
                    'success' => false,
                    'message' => 'The package does not satisfy the CPalius module contract.',
                    'dirName' => $dirName,
                    'problems' => $problems,
                ];
            }

            $filesystem = new Filesystem();

            if (is_dir($targetDir)) {
                if (!$overwrite) {
                    return [
                        'success' => false,
                        'message' => sprintf('"%s" is already installed. Enable overwrite to replace it.', $dirName),
                        'dirName' => $dirName,
                    ];
                }

                // The old files are kept aside until the new ones have been proven: replacing a LIVE module with code
                // that does not build would otherwise take the whole site down (the container is compiled from it).
                $aside = rtrim($this->modulesDir, '/\\').'/../../cp-core/var/update/module-upload-'.$dirName.'-'.bin2hex(random_bytes(4));
                $filesystem->mkdir(\dirname($aside));
                $filesystem->rename($targetDir, $aside);
                $filesystem->mkdir($this->modulesDir);
                $filesystem->mirror($sourceDir, $targetDir);

                $failure = $this->preflightFailure($targetDir);
                if ($failure !== null) {
                    $filesystem->remove($targetDir);
                    $filesystem->rename($aside, $targetDir);

                    return [
                        'success' => false,
                        'message' => sprintf('"%s" does not build with this installation; the previous version was kept. %s', $dirName, $failure),
                        'dirName' => $dirName,
                    ];
                }

                $filesystem->remove($aside);

                $failure = $this->upgradeFailure($targetDir);
                if ($failure !== null) {
                    return [
                        'success' => false,
                        'message' => sprintf('"%s" files were replaced, but its database upgrade failed. Run "cp:update" after fixing it. %s', $dirName, $failure),
                        'dirName' => $dirName,
                    ];
                }

                return [
                    'success' => true,
                    'message' => sprintf('"%s" was installed under cp-content/modules.', $dirName),
                    'dirName' => $dirName,
                ];
            }

            $filesystem->mkdir($this->modulesDir);
            $filesystem->mirror($sourceDir, $targetDir);

            return [
                'success' => true,
                'message' => sprintf('"%s" was installed under cp-content/modules.', $dirName),
                'dirName' => $dirName,
            ];
        } finally {
            (new Filesystem())->remove($extractDir);
        }
    }

    /**
     * Overwriting an installed module (active, or switched off with its data kept) must bring the database along:
     * activation only upgrades on a version bump, so new .sql files would otherwise never run. A module that was
     * never installed is left to its first activation. Returns the reason the upgrade failed, or null.
     */
    private function upgradeFailure(string $moduleDir): ?string
    {
        $manifest = ModuleManifest::fromDirectory($moduleDir);
        if ($this->lifecycle === null || $manifest === null || $this->lifecycle->installedVersion($manifest->dirName) === null) {
            return null;
        }

        try {
            $outcome = $this->lifecycle->onActivated($manifest);
            if ($outcome['message'] !== null) {
                return $outcome['message'];
            }

            $this->lifecycle->applyPendingSql($manifest);
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Only a module that is already ACTIVE can break the live container; for any other the activation dry-run is
     * the gate. Returns the reason the new files do not build, or null.
     */
    private function preflightFailure(string $moduleDir): ?string
    {
        if ($this->preflight === null || $this->activeModules === null) {
            return null;
        }

        $class = ModuleManifest::fromDirectory($moduleDir)?->bundle;
        if ($class === null || !\in_array($class, $this->activeModules->read(), true)) {
            return null;
        }

        $check = $this->preflight->check();

        return $check['ok'] ? null : ContainerPreflight::summarize($check['output']);
    }

    /**
     * @return array{success: bool, message: string}
     */
    public function delete(string $dirName, bool $purgeData = true): array
    {
        // Deleting a module removes it like a WordPress plugin: nothing of it stays behind.
        $purgeData = true;

        if (preg_match('/^[A-Z][A-Za-z0-9]+$/', $dirName) !== 1) {
            return ['success' => false, 'message' => 'Invalid module directory name.'];
        }

        $targetDir = rtrim($this->modulesDir, '/\\').'/'.$dirName;
        if (!is_dir($targetDir)) {
            return ['success' => false, 'message' => sprintf('"%s" is not installed.', $dirName)];
        }

        // A folder without a loadable bundle (broken or half-uploaded) was never active and owns no data: just remove it.
        if (ModuleManifest::fromDirectory($targetDir)?->bundle === null) {
            $this->addons?->removeParent($dirName);
            (new Filesystem())->remove($targetDir);

            return ['success' => true, 'message' => sprintf('"%s" was deleted.', $dirName)];
        }

        $deactivate = $this->moduleActivator->deactivate($dirName, $purgeData);
        if (!$deactivate['success']) {
            return ['success' => false, 'message' => $deactivate['message']];
        }

        // Add-ons belong to their module: they leave with it (Law 9.1). They are data, not container, so now is fine.
        $this->addons?->removeParent($dirName);

        // Deleting $targetDir here, synchronously, used to mean every request served
        // between now and CacheRebuildManager's deferred rebuild — including the
        // redirect this action itself sends the admin's own browser to — hit a
        // container compiled while this module's files still existed. Its Twig
        // loader factory has this module's Resources/views path baked in as a
        // literal string; Twig validates that path exists on every instantiation,
        // not just at compile time, so it threw for every single request in that
        // window (Twig\Error\LoaderError, "directory does not exist"), not just an
        // unlucky concurrent one.
        //
        // deactivate() just registered a shutdown function (via
        // CacheRebuildManager::clearSymfonyCache()) that purges and rebuilds the
        // container after this response is sent. Registering this removal as a
        // second shutdown function runs it after that one (PHP calls them in
        // registration order), once the container being served no longer
        // references this directory at all — closing the gap instead of racing it.
        register_shutdown_function(static function () use ($targetDir): void {
            (new Filesystem())->remove($targetDir);
        });

        return [
            'success' => true,
            'message' => $purgeData
                ? sprintf('"%s" was deleted and its data was removed.', $dirName)
                : sprintf('"%s" was deleted from the filesystem. Data was kept.', $dirName),
        ];
    }

    /**
     * @param array{description?: string, author?: string} $fields
     *
     * @return array{success: bool, message: string}
     */
    public function updateManifest(string $dirName, array $fields): array
    {
        if (preg_match('/^[A-Z][A-Za-z0-9]+$/', $dirName) !== 1) {
            return ['success' => false, 'message' => 'Invalid module directory name.'];
        }

        $moduleDir = rtrim($this->modulesDir, '/\\').'/'.$dirName;
        $manifestFile = $moduleDir.'/module.json';
        if (!is_file($manifestFile)) {
            return ['success' => false, 'message' => 'module.json was not found.'];
        }

        try {
            $data = json_decode((string) file_get_contents($manifestFile), true, 32, \JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'module.json could not be parsed.'];
        }

        if (!\is_array($data)) {
            return ['success' => false, 'message' => 'module.json is invalid.'];
        }

        if (array_key_exists('description', $fields) && \is_string($fields['description'])) {
            $data['description'] = $fields['description'];
        }
        if (array_key_exists('author', $fields) && \is_string($fields['author'])) {
            $data['author'] = $fields['author'];
        }

        $json = json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return ['success' => false, 'message' => 'module.json could not be encoded.'];
        }

        file_put_contents($manifestFile, $json."\n");

        return ['success' => true, 'message' => sprintf('"%s" metadata was updated.', $dirName)];
    }

    /**
     * @return array{success: bool, message: string, moduleDir?: string, dirName?: string, problems?: list<string>}
     */
    public function extractZip(string $zipPath, string $extractDir): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return ['success' => false, 'message' => 'PHP zip extension is required to install modules from a ZIP file.'];
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['success' => false, 'message' => 'The ZIP archive could not be opened.'];
        }

        try {
            $unsafe = $this->scanZipEntries($zip);
            if ($unsafe !== []) {
                return ['success' => false, 'message' => 'The ZIP archive contains unsafe paths.', 'problems' => $unsafe];
            }

            if (!@mkdir($extractDir, 0775, true) && !is_dir($extractDir)) {
                return ['success' => false, 'message' => 'Temporary extract directory could not be created.'];
            }

            if (!$zip->extractTo($extractDir)) {
                return ['success' => false, 'message' => 'The ZIP archive could not be extracted.'];
            }
        } finally {
            $zip->close();
        }

        $moduleDir = $this->locateModuleRoot($extractDir);
        if ($moduleDir === null) {
            return ['success' => false, 'message' => 'The ZIP archive does not contain a module.json file.'];
        }

        $dirName = basename($moduleDir);
        if (preg_match('/^[A-Z][A-Za-z0-9]+$/', $dirName) !== 1) {
            $manifest = ModuleManifest::fromDirectory($moduleDir);
            $dirName = $manifest?->name ?? $dirName;
        }

        if (preg_match('/^[A-Z][A-Za-z0-9]+$/', $dirName) !== 1) {
            return [
                'success' => false,
                'message' => 'Module directory name must be PascalCase alphanumeric (e.g. Pages).',
            ];
        }

        return ['success' => true, 'message' => 'ok', 'moduleDir' => $moduleDir, 'dirName' => $dirName];
    }

    /**
     * @return list<string>
     */
    private function scanZipEntries(\ZipArchive $zip): array
    {
        $problems = [];
        $count = $zip->numFiles;

        for ($i = 0; $i < $count; ++$i) {
            $name = $zip->getNameIndex($i);
            if (!\is_string($name) || $name === '') {
                continue;
            }

            $entryProblems = ModulePackageContract::zipEntryProblems($name);
            foreach ($entryProblems as $problem) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    private function locateModuleRoot(string $extractDir): ?string
    {
        $direct = $extractDir.'/module.json';
        if (is_file($direct)) {
            return $extractDir;
        }

        foreach (scandir($extractDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $candidate = $extractDir.'/'.$entry;
            if (is_dir($candidate) && is_file($candidate.'/module.json')) {
                return $candidate;
            }
        }

        return null;
    }
}
