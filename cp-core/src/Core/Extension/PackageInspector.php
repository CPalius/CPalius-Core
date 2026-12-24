<?php

declare(strict_types=1);

namespace App\Core\Extension;

use App\Core\Malware\MalwareRules;
use App\Core\Malware\MalwareScanService;
use App\Core\Module\ModulePackageContract;
use App\Core\Module\ModulePackageService;
use App\Core\Theme\ThemePackageContract;
use App\Core\Theme\ThemePackageService;
use App\Core\Version\CpVersion;
use Composer\Semver\VersionParser;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Decides whether a ZIP sent by a third-party author may even be shown to a reviewer.
 *
 * This is the first of two gates. The second is the human review in the showcase and the third is the
 * signing machine, which runs this same inspection again before anything is signed: a package is never
 * trusted because an earlier stage said it was fine.
 *
 * It composes what the core already enforces for a manual upload (unsafe paths, module and theme
 * contracts, the static malware rules) and adds what a public store needs on top: size and zip-bomb
 * limits, a single top-level folder, a strict manifest, no executables, and reserved names.
 *
 * The malware scan runs regardless of the site's "security.malware_mode": an operator who switched the
 * upload guard off for their own site still must not receive unscanned code from strangers.
 */
final class PackageInspector
{
    /** Community packages are far smaller than the 32 MB the installer tolerates for the project's own. */
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_ENTRIES = 3000;
    public const MAX_UNPACKED_BYTES = 64 * 1024 * 1024;

    /** A single member that expands more than this many times is treated as a zip bomb. */
    private const MAX_RATIO = 100;
    private const RATIO_FLOOR_BYTES = 1048576;

    public const MODULE_NAME_PATTERN = '/^[A-Z][A-Za-z0-9]{2,39}$/';
    public const THEME_NAME_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /**
     * Names that read as part of the platform even though no module of that name ships. Nobody may publish under them.
     * Lower case; compared case-insensitively.
     */
    public const RESERVED_NAMES = ['core', 'app', 'admin', 'aacp', 'studio', 'system', 'security', 'update', 'updates', 'store', 'cpalius', 'symfony', 'doctrine', 'vendor', 'default', 'test'];

    /** Files that have no business in a CMS extension, whatever the folder. */
    private const FORBIDDEN_EXTENSIONS = [
        'exe', 'dll', 'so', 'dylib', 'bat', 'cmd', 'com', 'scr', 'msi', 'sh', 'bash', 'phar', 'jar', 'war',
        'cgi', 'pl', 'py', 'rb', 'htaccess', 'htpasswd', 'user.ini',
    ];

    public function __construct(
        private readonly ModulePackageService $modulePackages,
        private readonly ThemePackageService $themePackages,
        private readonly MalwareScanService $malware,
    ) {
    }

    /**
     * @param string       $type          "modules" or "themes"
     * @param list<string> $reservedNames names that belong to the project or to another author (compared case-insensitively)
     */
    public function inspect(string $zipPath, string $type, array $reservedNames = []): PackageInspection
    {
        if (!\in_array($type, ['modules', 'themes'], true)) {
            return PackageInspection::rejected($type, ['Unknown extension type.']);
        }

        if (!is_file($zipPath)) {
            return PackageInspection::rejected($type, ['The package file is missing.']);
        }

        $size = (int) filesize($zipPath);
        $sha256 = (string) hash_file('sha256', $zipPath);
        $problems = self::zipProblems($zipPath);

        if ($problems !== []) {
            return PackageInspection::rejected($type, $problems, $sha256, $size);
        }

        $work = sys_get_temp_dir().'/cpalius-inspect-'.bin2hex(random_bytes(8));
        $fs = new Filesystem();

        try {
            return $this->inspectExtracted($zipPath, $type, $reservedNames, $work, $sha256, $size);
        } catch (\Throwable $e) {
            return PackageInspection::rejected($type, ['The package could not be inspected: '.$e->getMessage()], $sha256, $size);
        } finally {
            $fs->remove($work);
        }
    }

    /**
     * @param list<string> $reservedNames
     */
    private function inspectExtracted(string $zipPath, string $type, array $reservedNames, string $work, string $sha256, int $size): PackageInspection
    {
        $result = $type === 'modules'
            ? $this->modulePackages->extractZip($zipPath, $work)
            : $this->themePackages->extractZip($zipPath, $work);

        $dir = $result['moduleDir'] ?? $result['themeDir'] ?? null;
        $dirName = (string) ($result['dirName'] ?? '');

        if (!$result['success'] || !\is_string($dir)) {
            $detail = \array_slice($result['problems'] ?? [], 0, 5);

            return PackageInspection::rejected($type, array_merge([(string) ($result['message'] ?? 'The package could not be extracted.')], $detail), $sha256, $size);
        }

        $manifestFile = $dir.'/'.($type === 'modules' ? 'module.json' : 'theme.json');
        $manifest = json_decode((string) @file_get_contents($manifestFile), true);

        if (!\is_array($manifest)) {
            return PackageInspection::rejected($type, [basename($manifestFile).' is not valid JSON.'], $sha256, $size);
        }

        $errors = self::manifestProblems($manifest, $type, $dirName);

        foreach ($reservedNames as $reserved) {
            if (strcasecmp($reserved, $dirName) === 0) {
                $errors[] = \sprintf('The name "%s" is taken. Choose a different name for your %s.', $dirName, $type === 'modules' ? 'module' : 'theme');
                break;
            }
        }

        $errors = array_merge($errors, self::forbiddenFileProblems($dir));
        $errors = array_merge($errors, $type === 'modules' ? ModulePackageContract::problems($dir) : ThemePackageContract::packageProblems($dir));

        $findings = $this->malware->inspect($dir);
        $high = array_values(array_filter($findings, static fn (array $f): bool => ($f['severity'] ?? null) === MalwareRules::HIGH));
        $other = \count($findings) - \count($high);

        foreach (\array_slice($high, 0, 10) as $finding) {
            $errors[] = \sprintf('Blocked by the security scan: %s: %s (line %d)', (string) ($finding['path'] ?? ''), (string) ($finding['rule'] ?? ''), (int) ($finding['line'] ?? 0));
        }

        $warnings = [];

        if ($other > 0) {
            $warnings[] = \sprintf('The security scan reported %d lower-severity finding(s); the reviewer will read them.', $other);
        }

        $constraint = (string) ($manifest['core_version'] ?? '');

        if ($constraint !== '' && !self::constraintAllows($constraint, CpVersion::VERSION)) {
            $warnings[] = \sprintf('core_version "%s" does not include the core this store runs (%s).', $constraint, CpVersion::VERSION);
        }

        return new PackageInspection(
            $type,
            $dirName,
            (string) ($manifest['version'] ?? ''),
            $manifest,
            $sha256,
            $size,
            array_values(array_unique($errors)),
            $warnings,
            $findings,
        );
    }

    /**
     * Archive-level checks that need no extraction.
     *
     * @return list<string>
     */
    public static function zipProblems(string $zipPath): array
    {
        $size = (int) @filesize($zipPath);

        if ($size <= 0) {
            return ['The package is empty.'];
        }

        if ($size > self::MAX_BYTES) {
            return [\sprintf('The package is larger than %d MB.', self::MAX_BYTES / 1048576)];
        }

        $head = (string) @file_get_contents($zipPath, false, null, 0, 4);

        if (!str_starts_with($head, "PK\x03\x04")) {
            return ['The file is not a ZIP archive.'];
        }

        if (!class_exists(\ZipArchive::class)) {
            return ['The PHP zip extension is required to inspect packages.'];
        }

        $zip = new \ZipArchive();

        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            return ['The ZIP archive could not be opened.'];
        }

        try {
            $count = $zip->numFiles;

            if ($count === 0) {
                return ['The archive is empty.'];
            }

            if ($count > self::MAX_ENTRIES) {
                return [\sprintf('The archive has %d entries; the limit is %d.', $count, self::MAX_ENTRIES)];
            }

            $problems = [];
            $unpacked = 0;
            $roots = [];
            $seen = [];

            for ($i = 0; $i < $count; ++$i) {
                $stat = $zip->statIndex($i);
                $name = \is_array($stat) ? (string) $stat['name'] : '';

                if ($name === '' || str_contains($name, "\0")) {
                    $problems[] = 'The archive contains an entry with an invalid name.';
                    continue;
                }

                $normalized = str_replace('\\', '/', $name);

                // macOS Finder adds this folder when it zips; it carries no code and is not the author's fault.
                if (str_starts_with($normalized, '__MACOSX/')) {
                    continue;
                }

                $unpacked += (int) $stat['size'];

                if ($unpacked > self::MAX_UNPACKED_BYTES) {
                    return [\sprintf('The archive unpacks to more than %d MB.', self::MAX_UNPACKED_BYTES / 1048576)];
                }

                $compressed = (int) $stat['comp_size'];

                if ((int) $stat['size'] > self::RATIO_FLOOR_BYTES && $compressed > 0 && (int) $stat['size'] / $compressed > self::MAX_RATIO) {
                    $problems[] = \sprintf('"%s" expands suspiciously (zip bomb).', $normalized);
                }

                $opsys = 0;
                $attr = 0;

                if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                    $problems[] = \sprintf('Symbolic links are not allowed: %s', $normalized);
                }

                foreach (ModulePackageContract::zipEntryProblems($normalized) as $problem) {
                    $problems[] = $problem;
                }

                $key = strtolower($normalized);

                if (isset($seen[$key])) {
                    $problems[] = \sprintf('The archive lists "%s" more than once.', $normalized);
                }

                $seen[$key] = true;
                $first = explode('/', $normalized, 2);

                if (\count($first) === 1 && !str_ends_with($normalized, '/')) {
                    $problems[] = \sprintf('"%s" sits outside the extension folder. Put everything in one top-level folder named after the extension.', $normalized);
                }

                $roots[$first[0]] = true;
            }

            if (\count($roots) > 1) {
                $problems[] = 'The archive must contain exactly one top-level folder, named after the extension.';
            }

            return \array_slice(array_values(array_unique($problems)), 0, 20);
        } finally {
            $zip->close();
        }
    }

    /**
     * Manifest rules a public store needs. The module and theme contracts check the code layout; this checks
     * what ends up in the signed index.
     *
     * @param array<string, mixed> $manifest
     *
     * @return list<string>
     */
    public static function manifestProblems(array $manifest, string $type, string $dirName): array
    {
        $problems = [];
        $pattern = $type === 'modules' ? self::MODULE_NAME_PATTERN : self::THEME_NAME_PATTERN;

        if (preg_match($pattern, $dirName) !== 1) {
            $problems[] = $type === 'modules'
                ? 'The module folder must be PascalCase letters and digits, 3 to 40 characters (for example "EventCalendar").'
                : 'The theme folder must be lowercase kebab-case, for example "my-theme".';
        }

        if (preg_match('/^\d+\.\d+\.\d+$/', (string) ($manifest['version'] ?? '')) !== 1) {
            $problems[] = 'The manifest "version" must look like 1.2.3.';
        }

        $constraint = (string) ($manifest['core_version'] ?? '');

        if ($constraint === '') {
            $problems[] = 'The manifest needs a "core_version" range, for example ">=2.2 <3".';
        } else {
            try {
                (new VersionParser())->parseConstraints($constraint);
            } catch (\Throwable) {
                $problems[] = \sprintf('"core_version" is not a valid version range: %s', $constraint);
            }
        }

        $description = trim((string) ($manifest['description'] ?? ''));

        if ($description === '') {
            $problems[] = 'The manifest needs a "description".';
        } elseif (mb_strlen($description) > 500) {
            $problems[] = 'The manifest "description" is longer than 500 characters.';
        }

        if ($type === 'modules') {
            foreach (array_keys((array) ($manifest['requires'] ?? [])) as $required) {
                if (!\is_string($required) || preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $required) !== 1) {
                    $problems[] = 'A "requires" entry has an invalid module name.';
                    break;
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function forbiddenFileProblems(string $dir): array
    {
        $problems = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

        /** @var \SplFileInfo $file */
        foreach ($items as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $name = strtolower($file->getFilename());
            $extension = strtolower($file->getExtension());

            if (\in_array($extension, self::FORBIDDEN_EXTENSIONS, true) || \in_array($name, ['.htaccess', '.htpasswd', '.user.ini'], true)) {
                $problems[] = \sprintf('"%s" is not allowed in an extension package.', substr(str_replace('\\', '/', $file->getPathname()), \strlen($dir) + 1));
            }

            if (\count($problems) >= 10) {
                break;
            }
        }

        return $problems;
    }

    private static function constraintAllows(string $constraint, string $version): bool
    {
        try {
            return \Composer\Semver\Semver::satisfies($version, $constraint);
        } catch (\Throwable) {
            return false;
        }
    }
}
