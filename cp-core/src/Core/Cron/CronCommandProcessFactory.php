<?php

declare(strict_types=1);

namespace App\Core\Cron;

use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Builds an isolated "php bin/console <command>" Process for dispatcher and AACP "run now".
 */
final class CronCommandProcessFactory
{
    private const TIMEOUT_SECONDS = 300;

    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    public function create(string $commandName, ?string $commandArguments): Process
    {
        $consolePath = $this->projectDir.'/cp-core/bin/console';

        $commandLine = [self::phpBinary(), $consolePath, $commandName];

        if ($commandArguments !== null && trim($commandArguments) !== '') {
            foreach (preg_split('/\s+/', trim($commandArguments)) as $argument) {
                $commandLine[] = $argument;
            }
        }

        $process = new Process($commandLine, $this->projectDir.'/cp-core');
        $process->setTimeout(self::TIMEOUT_SECONDS);

        return $process;
    }

    /**
     * The PHP CLI to start console subprocesses with. Under PHP-FPM (the /cron/execute endpoint, AACP "Run now")
     * PHP_BINARY is the FPM daemon and PATH is usually cleared, so a bare "php" is not found or is another version
     * (composer then refuses to boot). Prefer CP_PHP_BINARY, then the CLI of the running version next to this PHP.
     */
    public static function phpBinary(): string
    {
        $override = trim((string) ($_SERVER['CP_PHP_BINARY'] ?? $_ENV['CP_PHP_BINARY'] ?? (getenv('CP_PHP_BINARY') ?: '')));
        if ($override !== '') {
            return $override;
        }
        if (\in_array(\PHP_SAPI, ['cli', 'phpdbg'], true) && \PHP_BINARY !== '') {
            return \PHP_BINARY;
        }
        $v = \PHP_MAJOR_VERSION.'.'.\PHP_MINOR_VERSION;
        foreach ([\PHP_BINDIR.'/php'.$v, \PHP_BINDIR.'/php', '/usr/bin/php'.$v, '/usr/local/bin/php'.$v, '/usr/local/bin/php', '/usr/bin/php'] as $candidate) {
            if (@is_file($candidate) && @is_executable($candidate)) {
                return $candidate;
            }
        }
        $found = (new PhpExecutableFinder())->find();

        return $found !== false ? $found : 'php';
    }
}
