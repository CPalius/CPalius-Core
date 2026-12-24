<?php

declare(strict_types=1);

namespace App\Core\Addon;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Hard package rules for every add-on (Law 9). A first, simple screen: nobody can inspect everything a third
 * party ships, so the user stays responsible for what they install, but nothing that is plainly out of bounds
 * gets in. Returns human-readable problems; an empty list means the package passes.
 *
 * An add-on is data the core interprets: templates, styles, translations, settings, permissions. It carries no
 * PHP and no JavaScript in this core version, and it can only plug into extension points its parent published.
 */
final class AddonPackageContract
{
    public const NAME_PATTERN = '/^[A-Z][A-Za-z0-9]+$/';

    public const MAX_FILES = 300;
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Extensions a declarative add-on may contain. Anything else, PHP and JS above all, is refused. */
    private const ALLOWED_EXTENSIONS = ['twig', 'css', 'json', 'yaml', 'yml', 'md', 'txt', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'svg', 'woff', 'woff2'];

    /** Twig constructs that reach arbitrary PHP callables or the template internals. */
    private const TWIG_DENY = [
        'raw_filter' => '/\|\s*raw\b/',
        'callable_filter' => '/\|\s*(?:filter|map|reduce|sort|find)\s*\(/',
        'constant' => '/\bconstant\s*\(/',
        'self_reference' => '/\b_self\b|\b_context\b/',
        'attribute_call' => '/\battribute\s*\(/',
        'dump' => '/\bdump\s*\(/',
        'sandbox_tag' => '/\{%-?\s*(?:sandbox|apply\s+raw)\b/',
        'active_html' => '/<\s*(?:script|iframe|object|embed|link|meta|base|style|form|frame|frameset|applet)\b|\bon[a-z]{3,}\s*=|javascript\s*:|data\s*:\s*text\/html/i',
        // A range such as 1..99999999 would let a template spin the server.
        'range_operator' => '/\{[{%][^}]*\.\.[^}]*[}%]\}/',
        // Templates are self-contained: nothing may pull in another template (the core's or a module's) or run code.
        'template_tag' => '/\{%-?\s*(?:include|extends|embed|import|from|use|do|flush|autoescape|cache|guard)\b/',
        'template_function' => '/\b(?:include|source|parent|block|template_from_string)\s*\(/',
    ];

    private const PERMISSION_PATTERNS = [
        '/^db\.own_tables$/',
        '/^mail\.send$/',
        '/^scope:[a-z]+(?:\.[a-z_]+)+$/',
        '/^hook:[a-z0-9_.\-]+$/',
        '/^http:[a-z0-9.\-]+$/',
    ];

    /**
     * @param list<string>|null $parentExtensionPoints null when the parent is not installed (checked separately)
     *
     * @return list<string>
     */
    public static function problems(string $addonDir, ?array $parentExtensionPoints = null): array
    {
        $addonDir = rtrim($addonDir, '/\\');
        $problems = [];

        if (preg_match(self::NAME_PATTERN, basename($addonDir)) !== 1) {
            $problems[] = 'Add-on directory name must be PascalCase alphanumeric (e.g. ForumPolls).';
        }

        $manifest = AddonManifest::fromDirectory($addonDir);
        if ($manifest === null) {
            return [...$problems, 'addon.json is missing or invalid.'];
        }

        if ($manifest->name !== basename($addonDir)) {
            $problems[] = 'addon.json "name" must equal the add-on directory name.';
        }
        if (preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.\-]+)?$/', $manifest->version) !== 1) {
            $problems[] = 'addon.json "version" must look like 1.0.0.';
        }
        if (preg_match(self::NAME_PATTERN, $manifest->parent) !== 1) {
            $problems[] = 'addon.json "parent" is required: an add-on is always written for one module, never for the core.';
        }
        if ($manifest->parent !== '' && !str_starts_with($manifest->name, $manifest->parent)) {
            $problems[] = sprintf('The add-on name must start with its module name (e.g. %sPolls), so names never collide.', $manifest->parent);
        }
        if (!\in_array($manifest->class, AddonManifest::CLASSES, true)) {
            $problems[] = 'addon.json "class" must be one of: '.implode(', ', AddonManifest::CLASSES).'.';
        } elseif (!\in_array($manifest->class, AddonManifest::SUPPORTED_CLASSES, true)) {
            $problems[] = sprintf('Add-on class "%s" is not supported by this core version yet; only "%s" is.', $manifest->class, implode('", "', AddonManifest::SUPPORTED_CLASSES));
        }

        foreach ($manifest->permissions as $permission) {
            if (!self::permissionKnown($permission)) {
                $problems[] = sprintf('Unknown permission "%s".', $permission);
            }
        }

        if ($manifest->extensionPoints === []) {
            $problems[] = 'An add-on must plug into at least one extension point of its parent ("extension_points").';
        }
        foreach ($manifest->extensionPoints as $point => $template) {
            if ($parentExtensionPoints !== null && !\in_array($point, $parentExtensionPoints, true)) {
                $problems[] = sprintf('"%s" does not publish the extension point "%s".', $manifest->parent, $point);
            }
            if (!self::safeRelativePath($template) || !is_file($addonDir.'/'.$template)) {
                $problems[] = sprintf('Extension point "%s": template "%s" is missing or its path is not allowed.', $point, $template);
            }
        }

        return [...$problems, ...self::contentProblems($addonDir), ...\App\Core\Module\ModuleTranslationContract::extensionProblems($addonDir)];
    }

    /**
     * @return list<string>
     */
    private static function contentProblems(string $addonDir): array
    {
        $problems = [];
        $files = 0;
        $bytes = 0;

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($addonDir, \FilesystemIterator::SKIP_DOTS));

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isLink()) {
                $problems[] = sprintf('Symbolic links are not allowed: %s', $file->getFilename());
                continue;
            }
            if (!$file->isFile()) {
                continue;
            }

            ++$files;
            $bytes += (int) $file->getSize();
            $relative = str_replace('\\', '/', substr($file->getPathname(), \strlen($addonDir) + 1));
            $extension = strtolower($file->getExtension());

            if (!\in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
                $problems[] = sprintf('%s: file type ".%s" is not allowed in an add-on (no PHP, no JavaScript).', $relative, $extension);
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());

            if ($extension === 'json') {
                try {
                    json_decode($contents, true, 32, \JSON_THROW_ON_ERROR);
                } catch (\Throwable) {
                    $problems[] = sprintf('%s is not valid JSON.', $relative);
                }
            } elseif ($extension === 'yaml' || $extension === 'yml') {
                try {
                    Yaml::parse($contents);
                } catch (ParseException $e) {
                    $problems[] = sprintf('%s is not valid YAML: %s', $relative, $e->getMessage());
                }
            } elseif ($extension === 'twig') {
                foreach (self::TWIG_DENY as $rule => $pattern) {
                    if (preg_match($pattern, $contents) === 1) {
                        $problems[] = sprintf('%s: template construct refused (%s).', $relative, $rule);
                    }
                }

                // Loops over parent data multiply: more than two levels deep could keep the server busy.
                $depth = $deepest = 0;
                preg_match_all('/\{%-?\s*(end)?for\b/', $contents, $loops);
                foreach ($loops[1] as $closing) {
                    $depth += $closing === 'end' ? -1 : 1;
                    $deepest = max($deepest, $depth);
                }
                if ($deepest > 2) {
                    $problems[] = sprintf('%s: loops may be nested two levels deep at most.', $relative);
                }
            } elseif ($extension === 'svg' && preg_match('/<\s*script\b|\bon[a-z]{3,}\s*=|javascript\s*:|<\s*foreignObject\b/i', $contents) === 1) {
                $problems[] = sprintf('%s: SVG with active content is refused.', $relative);
            } elseif ($extension === 'css' && preg_match('/@import|expression\s*\(|behavior\s*:|-moz-binding|url\s*\(\s*[\'"]?\s*(?:https?:|\/\/|javascript:)/i', $contents) === 1) {
                $problems[] = sprintf('%s: CSS may not import or load anything from outside the package.', $relative);
            }
        }

        if ($files > self::MAX_FILES) {
            $problems[] = sprintf('The package has %d files; the limit is %d.', $files, self::MAX_FILES);
        }
        if ($bytes > self::MAX_BYTES) {
            $problems[] = sprintf('The package is %d KB; the limit is %d KB.', intdiv($bytes, 1024), intdiv(self::MAX_BYTES, 1024));
        }

        return $problems;
    }

    public static function permissionKnown(string $permission): bool
    {
        foreach (self::PERMISSION_PATTERNS as $pattern) {
            if (preg_match($pattern, $permission) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function safeRelativePath(string $path): bool
    {
        return $path !== ''
            && !str_contains($path, '..')
            && !str_starts_with($path, '/')
            && !str_contains($path, '\\')
            && !str_contains($path, "\0")
            && preg_match('#^[A-Za-z0-9_./\-]+$#', $path) === 1;
    }
}
