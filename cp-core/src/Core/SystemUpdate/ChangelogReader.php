<?php

declare(strict_types=1);

namespace App\Core\SystemUpdate;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The release notes screen reads CHANGELOG.md, which ships with every release, so the notes of an installed
 * version are always on the site itself and need no network.
 */
final class ChangelogReader
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @return array<string, array{version: string, date: string, text: string}> newest first
     */
    public function all(): array
    {
        $file = $this->projectDir.'/CHANGELOG.md';
        $raw = is_file($file) ? (string) file_get_contents($file) : '';

        return self::parse($raw);
    }

    /**
     * @return array<string, array{version: string, date: string, text: string}>
     */
    public static function parse(string $markdown): array
    {
        $entries = [];
        $parts = preg_split('/^##\s+\[?(\d+\.\d+\.\d+(?:\.\d+)?)\]?\s*(?:[-–—]\s*([0-9-]+))?\s*$/m', $markdown, -1, \PREG_SPLIT_DELIM_CAPTURE);

        if (!\is_array($parts)) {
            return [];
        }

        for ($i = 1; $i + 2 < \count($parts) + 1; $i += 3) {
            $version = $parts[$i] ?? '';
            if ($version === '') {
                break;
            }

            $entries[$version] = ['version' => $version, 'date' => (string) ($parts[$i + 1] ?? ''), 'text' => trim((string) ($parts[$i + 2] ?? ''))];
        }

        uksort($entries, static fn (string $a, string $b): int => version_compare($b, $a));

        return $entries;
    }
}
