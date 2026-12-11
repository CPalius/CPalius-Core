<?php

declare(strict_types=1);

namespace App\Core\SystemUpdate;

use App\Core\Version\ProtectedPaths;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The file-level half of an update: unpack a release, hash it, decide what differs from the live tree, and
 * which files the release no longer ships. No network, no database, so it can be tested on a temp directory.
 */
final class ReleaseTree
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @return string the directory holding the release (archives are often wrapped in one folder)
     */
    public function extract(string $archive, string $staging, bool $flat = false): string
    {
        $zip = new \ZipArchive();

        if ($zip->open($archive) !== true) {
            throw new \RuntimeException('The package could not be opened.');
        }

        // Zip-slip: checked for every entry before a single byte is extracted.
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);

            if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\') || preg_match('#^[a-zA-Z]:#', $name) === 1) {
                $zip->close();

                throw new \RuntimeException('The package contains an unsafe path: '.$name);
            }
        }

        $ok = $zip->extractTo($staging);
        $zip->close();

        if ($ok !== true) {
            throw new \RuntimeException('The package could not be unpacked.');
        }

        if ($flat || is_file($staging.'/composer.json')) {
            return $staging;
        }

        $entries = array_values(array_diff(scandir($staging) ?: [], ['.', '..']));

        if (\count($entries) === 1 && is_dir($staging.'/'.$entries[0])) {
            return $staging.'/'.$entries[0];
        }

        throw new \RuntimeException('The package layout is not recognised.');
    }

    /**
     * @return array<string, string> relative path => sha256, protected paths left out
     */
    public function hash(string $root): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );

        foreach ($iterator as $item) {
            if (!$item->isFile() || $item->isLink()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($item->getPathname(), \strlen($root) + 1));

            if (ProtectedPaths::isProtected($relative)) {
                continue;
            }

            $files[$relative] = (string) hash_file('sha256', $item->getPathname());
        }

        ksort($files);

        return $files;
    }

    /**
     * Which staged files differ from the live ones. Size is compared first, so unchanged vendor files cost a stat.
     *
     * @param array<string, string> $all
     *
     * @return array{0: list<string>, 1: list<string>} changed (including new), created
     */
    public function diff(string $stageRoot, array $all): array
    {
        $changed = [];
        $created = [];

        foreach ($all as $relative => $hash) {
            $live = $this->projectDir.'/'.$relative;

            if (!is_file($live)) {
                $changed[] = $created[] = $relative;
            } elseif (filesize($live) !== filesize($stageRoot.'/'.$relative) || !hash_equals($hash, (string) hash_file('sha256', $live))) {
                $changed[] = $relative;
            }
        }

        return [$changed, $created];
    }

    /**
     * @param list<string> $changed
     */
    public function lint(string $stageRoot, array $changed): void
    {
        foreach ($changed as $relative) {
            if (!str_ends_with($relative, '.php')) {
                continue;
            }

            try {
                token_get_all((string) file_get_contents($stageRoot.'/'.$relative), \TOKEN_PARSE);
            } catch (\ParseError $e) {
                throw new \RuntimeException('PHP syntax error in '.$relative.': '.$e->getMessage());
            }
        }
    }

    /**
     * Files the previous update wrote that this release no longer ships.
     *
     * @param array<string, string> $all
     * @param array<string, string> $installedFiles path => sha256 written by the previous update
     *
     * @return list<string>
     */
    public function obsolete(array $all, array $installedFiles): array
    {
        $deleted = [];

        foreach (array_keys($installedFiles) as $relative) {
            $relative = (string) $relative;

            if (isset($all[$relative]) || ProtectedPaths::isProtected($relative) || str_contains($relative, '..') || !is_file($this->projectDir.'/'.$relative)) {
                continue;
            }

            $deleted[] = $relative;
        }

        return $deleted;
    }
}
