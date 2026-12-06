<?php

declare(strict_types=1);

namespace App\Core\Addon;

use App\Core\Module\ActiveModulesFileWriter;
use App\Core\Module\ModuleManifest;
use App\Core\Version\CpVersion;
use Composer\Semver\Semver;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Add-ons installed under cp-content/addons/<Parent>/<Name>, and whether each one may run.
 *
 * The listing reads the filesystem and one small state file, so only admin screens and the slot index builder
 * call it; no request path does. An add-on is "dormant" while its parent module is not active and
 * "incompatible" while the installed parent or core version is outside what the add-on declared (Law 9.3),
 * whatever its own switch says.
 */
final class AddonRegistry
{
    public const STATUS_ENABLED = 'enabled';
    public const STATUS_DISABLED = 'disabled';
    public const STATUS_DORMANT = 'dormant';
    public const STATUS_INCOMPATIBLE = 'incompatible';

    /** Faults inside this window switch an add-on off by itself. */
    private const STRIKE_LIMIT = 3;
    private const STRIKE_WINDOW = 600;

    public function __construct(
        private readonly string $projectDir,
        private readonly ActiveModulesFileWriter $activeModules,
    ) {
    }

    public function addonsDir(): string
    {
        return $this->projectDir.'/cp-content/addons';
    }

    public function stateFile(): string
    {
        return $this->projectDir.'/cp-core/var/addons.json';
    }

    /**
     * @return list<array{parent: string, name: string, version: string, description: string, author: string, class: string, permissions: list<string>, extensionPoints: list<string>, parentVersion: string, status: string, reason: ?string}>
     */
    public function all(): array
    {
        $dir = $this->addonsDir();
        if (!is_dir($dir)) {
            return [];
        }

        $state = $this->readJson($this->stateFile());
        $parentsActive = $this->activeParents();
        $rows = [];

        foreach (scandir($dir) ?: [] as $parent) {
            if ($parent === '.' || $parent === '..' || !is_dir($dir.'/'.$parent)) {
                continue;
            }

            $parentVersion = $this->parentVersion($parent);

            foreach (scandir($dir.'/'.$parent) ?: [] as $name) {
                $manifest = $name === '.' || $name === '..' ? null : AddonManifest::fromDirectory($dir.'/'.$parent.'/'.$name);
                if ($manifest === null) {
                    continue;
                }

                $status = ($state[$parent.'/'.$name] ?? false) === true ? self::STATUS_ENABLED : self::STATUS_DISABLED;
                $reason = null;

                if (!isset($parentsActive[$parent])) {
                    $status = self::STATUS_DORMANT;
                    $reason = sprintf('Its parent module "%s" is not active.', $parent);
                } elseif (!self::fits($parentVersion, $manifest->parentVersion) || !self::fits(CpVersion::VERSION, $manifest->coreVersion ?? '*')) {
                    $status = self::STATUS_INCOMPATIBLE;
                    $reason = sprintf('Needs %s %s (installed: %s).', $parent, $manifest->parentVersion, $parentVersion ?? '-');
                }

                $rows[] = [
                    'parent' => $parent,
                    'name' => $name,
                    'version' => $manifest->version,
                    'description' => $manifest->description,
                    'author' => $manifest->author,
                    'class' => $manifest->class,
                    'permissions' => $manifest->permissions,
                    'extensionPoints' => array_keys($manifest->extensionPoints),
                    'parentVersion' => $manifest->parentVersion,
                    'status' => $status,
                    'reason' => $reason,
                ];
            }
        }

        return $rows;
    }

    /**
     * @return array{parent: string, name: string, version: string, description: string, author: string, class: string, permissions: list<string>, extensionPoints: list<string>, parentVersion: string, status: string, reason: ?string}|null
     */
    public function find(string $name): ?array
    {
        foreach ($this->all() as $row) {
            if ($row['name'] === $name) {
                return $row;
            }
        }

        return null;
    }

    public function setEnabled(string $parent, string $name, bool $enabled): void
    {
        $this->mutate($this->stateFile(), static function (array $state) use ($parent, $name, $enabled): array {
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
        $this->mutate($this->strikesFile(), static function (array $strikes) use ($parent, $name): array {
            unset($strikes[$parent.'/'.$name]);

            return $strikes;
        });
    }

    /**
     * Records a fault of a running add-on. Enough of them in a short time switch it off, so a broken or hostile
     * add-on cannot keep hurting a page; the next request simply renders without it.
     *
     * @return bool true when this strike switched the add-on off
     */
    public function strike(string $parent, string $name): bool
    {
        $switchedOff = false;
        $key = $parent.'/'.$name;
        $now = time();

        $this->mutate($this->strikesFile(), static function (array $strikes) use ($key, $now, &$switchedOff): array {
            $recent = array_values(array_filter((array) ($strikes[$key] ?? []), static fn (mixed $t): bool => \is_int($t) && $t > $now - self::STRIKE_WINDOW));
            $recent[] = $now;
            $strikes[$key] = $recent;
            $switchedOff = \count($recent) >= self::STRIKE_LIMIT;

            return $strikes;
        });

        if ($switchedOff) {
            $this->setEnabled($parent, $name, false);
        }

        return $switchedOff;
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

        return ModuleManifest::fromDirectory($this->projectDir.'/cp-content/modules/'.$parent)?->extensionPoints;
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
        if (preg_match(AddonPackageContract::NAME_PATTERN, $parent.$name) !== 1) {
            return null;
        }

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

        (new Filesystem())->remove($this->addonsDir().'/'.$parent);
    }

    public function parentInstalled(string $parent): bool
    {
        return preg_match(AddonPackageContract::NAME_PATTERN, $parent) === 1
            && is_file($this->projectDir.'/cp-content/modules/'.$parent.'/module.json');
    }

    /** Version constraint check that never throws: a constraint nobody can read fails closed. */
    public static function fits(?string $version, string $constraint): bool
    {
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true;
        }
        if ($version === null) {
            return false;
        }

        try {
            return Semver::satisfies($version, $constraint);
        } catch (\Throwable) {
            return false;
        }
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

    private function strikesFile(): string
    {
        return $this->projectDir.'/cp-core/var/addon_strikes.json';
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }

        try {
            $data = json_decode((string) file_get_contents($file), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }

        return \is_array($data) ? $data : [];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    private function mutate(string $file, callable $change): void
    {
        if (!is_dir(\dirname($file))) {
            @mkdir(\dirname($file), 0775, true);
        }

        $handle = @fopen($file, 'c+');
        if ($handle === false || !flock($handle, \LOCK_EX)) {
            return;
        }

        try {
            $current = json_decode((string) stream_get_contents($handle), true);
            $next = $change(\is_array($current) ? $current : []);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($next, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n");
        } finally {
            flock($handle, \LOCK_UN);
            fclose($handle);
        }
    }
}
