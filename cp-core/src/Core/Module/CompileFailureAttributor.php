<?php

declare(strict_types=1);

namespace App\Core\Module;

/**
 * Works out which active modules a container-compile error points at (an autowiring error names the module's
 * class, a bad services.yaml names its file). Pure: no container, no I/O.
 */
final class CompileFailureAttributor
{
    /** A missing environment variable is the server's fault, not a module's: switching modules off would outlive the fix. */
    public static function isEnvironmentFailure(\Throwable $error): bool
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof \Symfony\Component\DependencyInjection\Exception\EnvNotFoundException) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $moduleBundleClasses the active module bundle classes, e.g. Modules\Tours\ToursModule
     *
     * @return list<string> the subset the error mentions; empty when it cannot be attributed
     */
    public static function culprits(\Throwable $error, array $moduleBundleClasses): array
    {
        $text = '';
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            $text .= "\n".$e->getMessage()."\n".$e->getFile();
        }
        // Some messages double the namespace separator.
        $text = str_replace('\\\\', '\\', $text);
        $paths = str_replace('\\', '/', $text);

        $hit = [];
        foreach ($moduleBundleClasses as $class) {
            $pos = strrpos($class, '\\');
            if ($pos === false) {
                continue;
            }
            $namespace = substr($class, 0, $pos + 1);
            $dir = explode('\\', $class)[1] ?? '';

            if (str_contains($text, $namespace) || ($dir !== '' && str_contains($paths, '/cp-content/modules/'.$dir.'/'))) {
                $hit[] = $class;
            }
        }

        return $hit;
    }
}
