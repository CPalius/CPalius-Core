<?php

declare(strict_types=1);

namespace App\Core\Addon;

use App\Core\Malware\MalwareGuard;
use App\Core\Module\ModuleDependencyChecker;
use App\Core\Module\ModulePackageContract;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * ZIP in, folder out for add-ons (Law 9). Installs only under cp-content/addons/<Parent>/<Name>, only for a parent
 * module that is already installed, and only after the contract and the malware screen pass. Nothing here writes
 * into cp-core, into the parent module, or into the container: an add-on can never change how the site builds.
 */
final class AddonPackageService
{
    private const MAX_ZIP_BYTES = 8 * 1024 * 1024;

    public function __construct(
        private readonly AddonRegistry $registry,
        private readonly ?MalwareGuard $malwareGuard = null,
        private readonly ?ModuleDependencyChecker $versions = null,
        private readonly string $coreVersion = '',
    ) {
    }

    /**
     * Returns null when the file is not an add-on package at all (no addon.json), so the caller can try the
     * module installer next.
     *
     * @return array{success: bool, message: string, parent?: string, name?: string, problems?: list<string>}|null
     */
    public function installFromUpload(UploadedFile $file, bool $overwrite = false): ?array
    {
        if (!$file->isValid() || !class_exists(\ZipArchive::class) || !str_ends_with(strtolower((string) $file->getClientOriginalName()), '.zip')) {
            return null;
        }

        $zip = new \ZipArchive();
        if ($zip->open($file->getPathname()) !== true) {
            return null;
        }

        try {
            if ($this->manifestEntry($zip) === null) {
                return null;
            }

            if ($file->getSize() !== false && $file->getSize() > self::MAX_ZIP_BYTES) {
                return $this->fail('The add-on ZIP must be 8 MB or smaller.');
            }

            $unsafe = $this->entryProblems($zip);
            if ($unsafe !== []) {
                return $this->fail('The ZIP archive contains unsafe or oversized content.', $unsafe);
            }

            $extractDir = sys_get_temp_dir().'/cpalius-addon-'.bin2hex(random_bytes(8));
            try {
                if (!@mkdir($extractDir, 0775, true) && !is_dir($extractDir)) {
                    return $this->fail('Temporary extract directory could not be created.');
                }
                if (!$zip->extractTo($extractDir.'/raw')) {
                    return $this->fail('The ZIP archive could not be extracted.');
                }
                $zip->close();

                return $this->installDirectory($this->locateRoot($extractDir.'/raw'), $overwrite, $extractDir);
            } finally {
                (new Filesystem())->remove($extractDir);
            }
        } finally {
            try {
                $zip->close();
            } catch (\Throwable) {
                // Already closed after extraction.
            }
        }
    }

    /**
     * @return array{success: bool, message: string}
     */
    public function delete(string $parent, string $name): array
    {
        if (preg_match(AddonPackageContract::NAME_PATTERN, $parent) !== 1 || preg_match(AddonPackageContract::NAME_PATTERN, $name) !== 1) {
            return ['success' => false, 'message' => 'Invalid add-on name.'];
        }

        $dir = $this->registry->addonsDir().'/'.$parent.'/'.$name;
        if (!is_dir($dir)) {
            return ['success' => false, 'message' => sprintf('"%s" is not installed.', $name)];
        }

        $this->registry->forget($parent, $name);
        $filesystem = new Filesystem();
        $filesystem->remove($dir);
        if (is_dir($this->registry->addonsDir().'/'.$parent) && (scandir($this->registry->addonsDir().'/'.$parent) ?: []) === ['.', '..']) {
            $filesystem->remove($this->registry->addonsDir().'/'.$parent);
        }

        return ['success' => true, 'message' => sprintf('"%s" was deleted.', $name)];
    }

    /**
     * @return array{success: bool, message: string, parent?: string, name?: string, problems?: list<string>}
     */
    private function installDirectory(?string $sourceDir, bool $overwrite, string $extractDir): array
    {
        if ($sourceDir === null) {
            return $this->fail('The ZIP archive does not contain an addon.json file.');
        }

        $manifest = AddonManifest::fromDirectory($sourceDir);
        if ($manifest === null) {
            return $this->fail('addon.json is missing or invalid.');
        }

        // The contract wants the directory to carry the add-on's name; the unpacked folder may not.
        if (preg_match(AddonPackageContract::NAME_PATTERN, $manifest->name) !== 1) {
            return $this->fail('addon.json "name" must be PascalCase alphanumeric (e.g. ForumPolls).');
        }
        $named = $extractDir.'/stage/'.$manifest->name;
        (new Filesystem())->mkdir(\dirname($named));
        (new Filesystem())->rename($sourceDir, $named);
        $sourceDir = $named;

        if (!$this->registry->parentInstalled($manifest->parent)) {
            return $this->fail(sprintf('Install the module "%s" first: an add-on only works inside its parent module.', $manifest->parent));
        }

        $problems = AddonPackageContract::problems($sourceDir, $this->registry->parentExtensionPoints($manifest->parent));
        $problems = [...$problems, ...$this->versionProblems($manifest)];
        if ($problems === [] && $this->malwareGuard !== null) {
            $problems = MalwareGuard::describe($this->malwareGuard->blockingFindingsForDirectory($sourceDir, 'addon_upload'));
        }
        if ($problems !== []) {
            return $this->fail('The package does not satisfy the CPalius add-on contract.', $problems) + ['parent' => $manifest->parent, 'name' => $manifest->name];
        }

        $target = $this->registry->addonsDir().'/'.$manifest->parent.'/'.$manifest->name;
        $filesystem = new Filesystem();

        if (is_dir($target) && !$overwrite) {
            return $this->fail(sprintf('"%s" is already installed. Enable overwrite to replace it.', $manifest->name));
        }

        // An update that asks for more than the version the user switched on must not run unseen: it goes back to
        // "disabled" until the user enables it again and sees the new permission list.
        $previous = $this->registry->installedPermissions($manifest->parent, $manifest->name);
        $widened = $previous !== null && array_diff($manifest->permissions, $previous) !== [];

        if (is_dir($target)) {
            // The previous copy stays until the new one is in place; a failed mirror puts it back.
            $aside = $target.'.old-'.bin2hex(random_bytes(4));
            $filesystem->rename($target, $aside);
            try {
                $filesystem->mirror($sourceDir, $target);
            } catch (\Throwable $e) {
                $filesystem->remove($target);
                $filesystem->rename($aside, $target);

                return $this->fail('The add-on could not be installed; the previous version was kept.');
            }
            $filesystem->remove($aside);
            if ($widened) {
                $this->registry->setEnabled($manifest->parent, $manifest->name, false);
            }
        } else {
            $filesystem->mkdir(\dirname($target));
            $filesystem->mirror($sourceDir, $target);
        }

        return [
            'success' => true,
            'message' => sprintf('"%s" was installed for %s. %s', $manifest->name, $manifest->parent, $widened ? 'It asks for new permissions, so it was switched off: review them and enable it again.' : ($previous !== null ? 'It keeps its on/off state.' : 'A new add-on stays switched off until you enable it.')),
            'parent' => $manifest->parent,
            'name' => $manifest->name,
        ];
    }

    /**
     * @return list<string>
     */
    private function versionProblems(AddonManifest $manifest): array
    {
        if ($this->versions === null) {
            return [];
        }

        $problems = [];
        $parentVersion = $this->registry->parentVersion($manifest->parent);
        if ($parentVersion !== null && !$this->versions->satisfies($parentVersion, $manifest->parentVersion)) {
            $problems[] = sprintf('Needs %s %s, but version %s is installed.', $manifest->parent, $manifest->parentVersion, $parentVersion);
        }
        if ($manifest->coreVersion !== null && $this->coreVersion !== '' && !$this->versions->satisfies($this->coreVersion, $manifest->coreVersion)) {
            $problems[] = sprintf('Needs CPalius core %s, but %s is installed.', $manifest->coreVersion, $this->coreVersion);
        }

        return $problems;
    }

    /**
     * @return list<string> problems found in the archive listing, before anything is extracted
     */
    private function entryProblems(\ZipArchive $zip): array
    {
        $problems = [];
        $bytes = 0;

        if ($zip->numFiles > AddonPackageContract::MAX_FILES * 2) {
            return ['The archive has too many entries.'];
        }

        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            foreach (ModulePackageContract::zipEntryProblems((string) $stat['name']) as $problem) {
                $problems[] = $problem;
            }
            $bytes += (int) $stat['size'];
        }

        // Declared uncompressed size, counted before extracting, so a zip bomb never reaches the disk.
        if ($bytes > AddonPackageContract::MAX_BYTES * 2) {
            $problems[] = 'The archive expands to more than the allowed size.';
        }

        return $problems;
    }

    private function manifestEntry(\ZipArchive $zip): ?string
    {
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === 'addon.json' || preg_match('#^[^/]+/addon\.json$#', $name) === 1) {
                return $name;
            }
        }

        return null;
    }

    private function locateRoot(string $extractDir): ?string
    {
        if (is_file($extractDir.'/addon.json')) {
            return $extractDir;
        }

        foreach (scandir($extractDir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_file($extractDir.'/'.$entry.'/addon.json')) {
                return $extractDir.'/'.$entry;
            }
        }

        return null;
    }

    /**
     * @param list<string> $problems
     *
     * @return array{success: false, message: string, problems?: list<string>}
     */
    private function fail(string $message, array $problems = []): array
    {
        return $problems === [] ? ['success' => false, 'message' => $message] : ['success' => false, 'message' => $message, 'problems' => $problems];
    }
}
