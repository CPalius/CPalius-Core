<?php

declare(strict_types=1);

namespace App\Core\Module;

/**
 * Modules the core has switched off on its own because they broke the container build.
 *
 * Dependency-free on purpose: the Kernel reads it before any container exists. A blocked module stays in
 * active_modules.php (so its data and settings are untouched) but is treated as quarantined until a healthy
 * version is installed or an administrator re-activates it and the pre-flight lint passes.
 */
final class ModuleQuarantineStore
{
    private readonly string $file;

    public function __construct(string $projectDir)
    {
        $this->file = rtrim($projectDir, '/\\').'/cp-core/var/log/blocked_modules.json';
    }

    /**
     * @return array<string, array{reason: string, at: string}>
     */
    public function all(): array
    {
        if (!is_file($this->file)) {
            return [];
        }

        return self::normalize(json_decode((string) @file_get_contents($this->file), true));
    }

    public function reason(string $moduleClass): ?string
    {
        return $this->all()[$moduleClass]['reason'] ?? null;
    }

    public function isBlocked(string $moduleClass): bool
    {
        return isset($this->all()[$moduleClass]);
    }

    public function block(string $moduleClass, string $reason): void
    {
        $this->mutate(static function (array $all) use ($moduleClass, $reason): array {
            $all[$moduleClass] = ['reason' => mb_strimwidth(trim($reason), 0, 400, '...'), 'at' => date('c')];

            return $all;
        });
    }

    public function release(string $moduleClass): void
    {
        $this->mutate(static function (array $all) use ($moduleClass): array {
            unset($all[$moduleClass]);

            return $all;
        });
    }

    /**
     * @return array<string, array{reason: string, at: string}>
     */
    private static function normalize(mixed $data): array
    {
        $out = [];

        foreach (\is_array($data) ? $data : [] as $class => $entry) {
            if (\is_string($class) && \is_array($entry)) {
                $out[$class] = ['reason' => (string) ($entry['reason'] ?? ''), 'at' => (string) ($entry['at'] ?? '')];
            }
        }

        return $out;
    }

    /**
     * @param callable(array<string, array{reason: string, at: string}>): array<string, array{reason: string, at: string}> $change
     */
    private function mutate(callable $change): void
    {
        $dir = \dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $handle = @fopen($this->file, 'c+');
        if ($handle === false) {
            return;
        }

        try {
            flock($handle, \LOCK_EX);
            rewind($handle);
            $new = $change(self::normalize(json_decode((string) stream_get_contents($handle), true)));
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($new, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
            fflush($handle);
            flock($handle, \LOCK_UN);
        } finally {
            fclose($handle);
        }
    }
}
