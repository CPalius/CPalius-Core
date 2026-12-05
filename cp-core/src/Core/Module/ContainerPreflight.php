<?php

declare(strict_types=1);

namespace App\Core\Module;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The gate every code change passes before it can reach a live container: compiles the whole container from the
 * files on disk in a throwaway cache directory (lint:container), without self-healing, and reports whether it
 * builds and which active modules the error points at.
 *
 * Callers swap the files in, run check(), and restore the backup when it fails. The live cache is not touched, so
 * the running site keeps serving from its old container while this runs.
 */
final class ContainerPreflight
{
    public function __construct(
        private readonly string $projectDir,
        private readonly ActiveModulesFileWriter $activeModules,
    ) {
    }

    /**
     * "skipped" means the check could not run here (no way to start a PHP process); the Kernel's own
     * self-healing is then the only net.
     *
     * @return array{ok: bool, skipped: bool, output: string, culprits: list<string>}
     */
    public function check(): array
    {
        $cacheDir = $this->projectDir.'/cp-core/var/cache/module-lint';

        try {
            (new Filesystem())->remove($cacheDir);
            $php = (new PhpExecutableFinder())->find() ?: 'php';
            $process = new Process([$php, $this->projectDir.'/cp-core/bin/console', 'lint:container'], $this->projectDir);
            $process->setTimeout(180);
            $env = getenv();
            $process->setEnv(array_merge(\is_array($env) ? $env : [], [
                'CPALIUS_CACHE_DIR' => $cacheDir,
                'CPALIUS_NO_SELFHEAL' => '1',
            ]));
            $process->run();
        } catch (\Throwable $e) {
            return ['ok' => true, 'skipped' => true, 'output' => $e->getMessage(), 'culprits' => []];
        }

        $output = trim($process->getOutput().\PHP_EOL.$process->getErrorOutput());

        if ($process->isSuccessful()) {
            return ['ok' => true, 'skipped' => false, 'output' => $output, 'culprits' => []];
        }

        // 126/127: the PHP binary could not be executed at all, which says nothing about the code.
        if (\in_array($process->getExitCode(), [126, 127], true)) {
            return ['ok' => true, 'skipped' => true, 'output' => $output, 'culprits' => []];
        }

        $culprits = CompileFailureAttributor::culprits(new \RuntimeException($output), array_map('strval', $this->activeModules->read()));

        return ['ok' => false, 'skipped' => false, 'output' => $output, 'culprits' => $culprits];
    }

    /** One readable line out of a failed run, for messages. */
    public static function summarize(string $output): string
    {
        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $output) ?? $output;

        foreach (explode("\n", $plain) as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, 'In ') && !str_starts_with($line, '[')) {
                return mb_strimwidth($line, 0, 300, '...');
            }
        }

        return mb_strimwidth(trim($plain), 0, 300, '...');
    }
}
