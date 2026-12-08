<?php

declare(strict_types=1);

namespace App\Core\Performance;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Changes single keys of an installed site's .env and leaves every other line as it is.
 * (EnvironmentWriter rebuilds the file from .env.example and is for installation only.)
 */
final class EnvFile
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @param array<string, string> $values
     *
     * @throws \DomainException with a translation key when the file cannot be changed
     */
    public function set(array $values): void
    {
        $path = $this->projectDir.'/.env';

        // .env.local.php would override whatever is written here.
        if (!is_file($path) || !is_writable($path) || is_file($path.'.local.php')) {
            throw new \DomainException('aacp.performance.env_not_writable');
        }

        $content = (string) file_get_contents($path);

        foreach ($values as $key => $value) {
            // Nothing that could start a new line, close the quotes or be interpolated.
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', $key) !== 1 || preg_match('/["\\\\$\x00-\x1F]/', $value) === 1) {
                throw new \DomainException('aacp.performance.invalid_address');
            }

            $line = $key.'="'.$value.'"';
            $pattern = '/^'.$key.'=[^\r\n]*/m';
            $content = preg_match($pattern, $content) === 1
                ? (string) preg_replace_callback($pattern, static fn (): string => $line, $content)
                : rtrim($content, "\r\n")."\n".$line."\n";
        }

        $this->replace($path, $content);

        // A cache rebuild started by this request must already see the new values.
        foreach ($values as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    /** Atomic, so an interrupted write can never leave a half .env behind. */
    private function replace(string $path, string $content): void
    {
        $directory = $this->projectDir.'/cp-core/var';
        @mkdir($directory, 0775, true);
        $temporary = $directory.'/env-'.bin2hex(random_bytes(8)).'.tmp';

        if (@file_put_contents($temporary, $content) !== \strlen($content)) {
            @unlink($temporary);

            throw new \DomainException('aacp.performance.env_not_writable');
        }

        @chmod($temporary, fileperms($path) & 0777);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new \DomainException('aacp.performance.env_not_writable');
        }
    }
}
