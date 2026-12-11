<?php

declare(strict_types=1);

namespace App\Core\SystemUpdate;

/**
 * Reads the Composer side of an installation: what composer.lock promises, what cp-includes/vendor really
 * holds, and what a release changes.
 *
 * CPalius ships cp-includes/vendor inside the release, so a library is updated by updating the core, never by
 * running Composer on a customer's server (shared hosting often has no Composer, no shell and no timeout
 * headroom). What the operator needs to see is therefore read-only: the list, whether vendor/ matches the lock,
 * and which libraries the last update moved.
 */
final class DependencyInspector
{
    /**
     * @return array<string, string> package name => version, from a composer.lock (runtime packages only)
     */
    public static function lockPackages(string $lockFile): array
    {
        $data = is_file($lockFile) ? json_decode((string) file_get_contents($lockFile), true) : null;
        $out = [];

        foreach ((array) ($data['packages'] ?? []) as $package) {
            if (\is_array($package) && isset($package['name'], $package['version'])) {
                $out[(string) $package['name']] = (string) $package['version'];
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * @return array<string, string> package name => version, from vendor/composer/installed.json
     */
    public static function installedPackages(string $projectDir): array
    {
        $file = $projectDir.'/cp-includes/vendor/composer/installed.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $list = \is_array($data) ? ($data['packages'] ?? $data) : [];
        $out = [];

        foreach ((array) $list as $package) {
            if (\is_array($package) && isset($package['name'], $package['version'])) {
                $out[(string) $package['name']] = (string) $package['version'];
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * What moving from one lock file to another adds, removes or bumps.
     *
     * @return list<array{name: string, from: string, to: string}> from is '' for a new package, to is '' for a removed one
     */
    public static function changes(string $fromLock, string $toLock): array
    {
        $from = self::lockPackages($fromLock);
        $to = self::lockPackages($toLock);
        $changes = [];

        foreach ($to as $name => $version) {
            if (($from[$name] ?? null) !== $version) {
                $changes[] = ['name' => $name, 'from' => $from[$name] ?? '', 'to' => $version];
            }
        }

        foreach ($from as $name => $version) {
            if (!isset($to[$name])) {
                $changes[] = ['name' => $name, 'from' => $version, 'to' => ''];
            }
        }

        return $changes;
    }

    /**
     * Libraries whose installed copy differs from composer.lock — a vendor/ that does not match the code.
     *
     * @return array{missing: list<string>, different: list<array{name: string, lock: string, installed: string}>}
     */
    public static function drift(string $projectDir): array
    {
        $lock = self::lockPackages($projectDir.'/composer.lock');
        $installed = self::installedPackages($projectDir);
        $missing = [];
        $different = [];

        if ($installed === []) {
            return ['missing' => [], 'different' => []];
        }

        foreach ($lock as $name => $version) {
            if (!isset($installed[$name])) {
                $missing[] = $name;
            } elseif ($installed[$name] !== $version) {
                $different[] = ['name' => $name, 'lock' => $version, 'installed' => $installed[$name]];
            }
        }

        return ['missing' => $missing, 'different' => $different];
    }
}
