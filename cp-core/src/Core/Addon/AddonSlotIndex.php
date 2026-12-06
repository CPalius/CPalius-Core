<?php

declare(strict_types=1);

namespace App\Core\Addon;

/**
 * Which enabled add-on fills which slot, compiled into one plain PHP array file (opcache serves it like any other
 * class file). A request that renders no slot never touches it; one that does pays a few stat() calls to learn
 * the file is still current, and nothing else (Law 0: nothing is scanned or parsed on the request path).
 *
 * The file records the files it was built from and is rebuilt when any of them changes, so switching an add-on
 * on or off, updating it, or stopping its parent module takes effect on the next request without a cache clear.
 */
final class AddonSlotIndex
{
    /** @var array{deps: array<string, string>, slots: array<string, list<array{parent: string, name: string, version: string, template: string}>>}|null */
    private ?array $memo = null;

    public function __construct(
        private readonly string $projectDir,
        private readonly AddonRegistry $registry,
    ) {
    }

    /**
     * @return list<array{parent: string, name: string, version: string, template: string}>
     */
    public function forPoint(string $point): array
    {
        return $this->load()['slots'][$point] ?? [];
    }

    public function invalidate(): void
    {
        $this->memo = null;
        @unlink($this->file());
    }

    public function addonDir(string $parent, string $name): string
    {
        return $this->registry->addonsDir().'/'.$parent.'/'.$name;
    }

    private function file(): string
    {
        return $this->projectDir.'/cp-core/var/cache/addon_slots.php';
    }

    /**
     * @return array{deps: array<string, string>, slots: array<string, list<array{parent: string, name: string, version: string, template: string}>>}
     */
    private function load(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $file = $this->file();
        if (is_file($file)) {
            try {
                $data = include $file;
            } catch (\Throwable) {
                $data = null;
            }

            if (\is_array($data) && isset($data['deps'], $data['slots']) && \is_array($data['deps']) && $this->current($data['deps'])) {
                return $this->memo = $data;
            }
        }

        return $this->memo = $this->build();
    }

    /**
     * @param array<mixed> $deps
     */
    private function current(array $deps): bool
    {
        foreach ($deps as $path => $stamp) {
            if (!\is_string($path) || $this->stamp($path) !== $stamp) {
                return false;
            }
        }

        return true;
    }

    private function stamp(string $path): string
    {
        $time = @filemtime($path);
        $size = @filesize($path);

        return $time === false || $size === false ? 'missing' : $time.':'.$size;
    }

    /**
     * @return array{deps: array<string, string>, slots: array<string, list<array{parent: string, name: string, version: string, template: string}>>}
     */
    private function build(): array
    {
        $deps = [];
        $slots = [];
        $watch = static function (string $path) use (&$deps): void {
            $deps[$path] = (static function (string $p): string {
                $time = @filemtime($p);
                $size = @filesize($p);

                return $time === false || $size === false ? 'missing' : $time.':'.$size;
            })($path);
        };

        $watch($this->projectDir.'/cp-core/config/active_modules.php');
        $watch($this->registry->stateFile());

        foreach ($this->registry->all() as $row) {
            $dir = $this->addonDir($row['parent'], $row['name']);
            $watch($dir.'/addon.json');
            $watch($this->projectDir.'/cp-content/modules/'.$row['parent'].'/module.json');

            if ($row['status'] !== AddonRegistry::STATUS_ENABLED) {
                continue;
            }

            $manifest = AddonManifest::fromDirectory($dir);
            if ($manifest === null) {
                continue;
            }

            foreach ($manifest->extensionPoints as $point => $template) {
                $slots[$point][] = ['parent' => $row['parent'], 'name' => $row['name'], 'version' => $row['version'], 'template' => $template];
            }
        }

        ksort($slots);
        $data = ['deps' => $deps, 'slots' => $slots];

        $file = $this->file();
        if (!is_dir(\dirname($file))) {
            @mkdir(\dirname($file), 0775, true);
        }
        $tmp = $file.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, '<?php return '.var_export($data, true).";\n") !== false && !@rename($tmp, $file)) {
            @unlink($tmp);
        }
        if (\function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }

        return $data;
    }
}
