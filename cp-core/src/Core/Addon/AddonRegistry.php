<?php

declare(strict_types=1);

namespace App\Core\Addon;

use App\Core\Module\ActiveModulesFileWriter;
use App\Core\Module\ModuleManifest;

/**
 * Add-ons installed under cp-content/addons/<Parent>/<Name>, and whether each one may run.
 *
 * Reads the filesystem and one small state file only when an admin screen asks; no request path calls it.
 * An add-on is "dormant" while its parent module is not active, whatever its own switch says (Law 9.3).
 */
final class AddonRegistry
{
    public const STATUS_ENABLED = 'enabled';
    public const STATUS_DISABLED = 'disabled';
    public const STATUS_DORMANT = 'dormant';

    public function __construct(
        private readonly string $projectDir,
        private readonly ActiveModulesFileWriter $activeModules,
    ) {
    }

    public function addonsDir(): string
    {
        return $this->projectDir.'/cp-content/addons';
    }

    /**
     * @return list<array{parent: string, name: string, version: string, description: string, author: string, class: string, permissions: list<string>, status: string, reason: ?string}>
     */
    public function all(): array
    {
        $dir = $this->addonsDir();
        if (!is_dir($dir)) {
            return [];
        }

        $state = $this->state();
        $parentsActive = $this->activeParents();
        $rows = [];

        foreach (scandir($dir) ?: [] as $parent) {
            if ($parent === '.' || $parent === '..' || !is_dir($dir.'/'.$parent)) {
                continue;
            }

            foreach (scandir($dir.'/'.$parent) ?: [] as $name) {
                $manifest = $name === '.' || $name === '..' ? null : AddonManifest::fromDirectory($dir.'/'.$parent.'/'.$name);
                if ($manifest === null) {
                    continue;
                }

                $enabled = ($state[$parent.'/'.$name] ?? false) === true;
                $dormant = !isset($parentsActive[$parent]);
                $rows[] = [
                    'parent' => $parent,
                    'name' => $name,
                    'version' => $manifest->version,
                    'description' => $manifest->description,
                    'author' => $manifest->author,
                    'class' => $manifest->class,
                    'permissions' => $manifest->permissions,
                    'status' => $dormant ? self::STATUS_DORMANT : ($enabled ? self::STATUS_ENABLED : self::STATUS_DISABLED),
                    'reason' => $dormant ? sprintf('Its parent module "%s" is not active.', $parent) : null,
                ];
            }
        }

        return $rows;
    }

    public function isEnabled(string $parent, string $name): bool
    {
        foreach ($this->all() as $row) {
            if ($row['parent'] === $parent && $row['name'] === $name) {
                return $row['status'] === self::STATUS_ENABLED;
            }
        }

        return false;
    }

    public function setEnabled(string $parent, string $name, bool $enabled): void
    {
        $this->mutate(static function (array $state) use ($parent, $name, $enabled): array {
            if ($enabled) {
                $state[$parent.'/'.$name] = true;
            } else {
                unset($state[$parent.'/'.$name]);
            }

            return $state;
        });
    }

    public function forget(string $parent, string $name): void
    {
        $this->setEnabled($parent, $name, false);
    }

    /**
     * Extension points a parent module publishes, or null when it is not installed.
     *
     * @return list<string>|null
     */
    public function parentExtensionPoints(string $parent): ?array
    {
        if (preg_match(AddonPackageContract::NAME_PATTERN, $parent) !== 1) {
            return null;
        }

        $manifest = ModuleManifest::fromDirectory($this->projectDir.'/cp-content/modules/'.$parent);

        return $manifest?->extensionPoints;
    }

    public function parentVersion(string $parent): ?string
    {
        return preg_match(AddonPackageContract::NAME_PATTERN, $parent) === 1
            ? ModuleManifest::fromDirectory($this->projectDir.'/cp-content/modules/'.$parent)?->version
            : null;
    }

    /**
     * Permissions of an installed add-on, or null when it is not installed.
     *
     * @return list<string>|null
     */
    public function installedPermissions(string $parent, string $name): ?array
    {
        return AddonManifest::fromDirectory($this->addonsDir().'/'.$parent.'/'.$name)?->permissions;
    }

    /** Removes every add-on of a module that is being deleted (Law 9.1: a parent carries its add-ons). */
    public function removeParent(string $parent): void
    {
        if (preg_match(AddonPackageContract::NAME_PATTERN, $parent) !== 1 || !is_dir($this->addonsDir().'/'.$parent)) {
            return;
        }

        foreach (scandir($this->addonsDir().'/'.$parent) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $this->forget($parent, $name);
            }
        }

        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->addonsDir().'/'.$parent);
    }

    public function parentInstalled(string $parent): bool
    {
        return preg_match(AddonPackageContract::NAME_PATTERN, $parent) === 1
            && is_file($this->projectDir.'/cp-content/modules/'.$parent.'/module.json');
    }

    /**
     * @return array<string, true>
     */
    private function activeParents(): array
    {
        $active = $this->activeModules->read();
        $parents = [];

        foreach (glob($this->projectDir.'/cp-content/modules/*', \GLOB_ONLYDIR) ?: [] as $moduleDir) {
            $bundle = ModuleManifest::fromDirectory($moduleDir)?->bundle;
            if ($bundle !== null && \in_array($bundle, $active, true)) {
                $parents[basename($moduleDir)] = true;
            }
        }

        return $parents;
    }

    private function stateFile(): string
    {
        return $this->projectDir.'/cp-core/var/addons.json';
    }

    /**
     * @return array<string, bool>
     */
    private function state(): array
    {
        $file = $this->stateFile();
        if (!is_file($file)) {
            return [];
        }

        try {
            $data = json_decode((string) file_get_contents($file), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }

        return \is_array($data) ? array_filter($data, static fn (mixed $v): bool => $v === true) : [];
    }

    /**
     * @param callable(array<string, bool>): array<string, bool> $change
     */
    private function mutate(callable $change): void
    {
        $file = $this->stateFile();
        if (!is_dir(\dirname($file))) {
            @mkdir(\dirname($file), 0775, true);
        }

        $handle = @fopen($file, 'c+');
        if ($handle === false || !flock($handle, \LOCK_EX)) {
            return;
        }

        try {
            $current = json_decode((string) stream_get_contents($handle), true);
            $next = $change(\is_array($current) ? array_filter($current, static fn (mixed $v): bool => $v === true) : []);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($next, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n");
        } finally {
            flock($handle, \LOCK_UN);
            fclose($handle);
        }
    }
}
