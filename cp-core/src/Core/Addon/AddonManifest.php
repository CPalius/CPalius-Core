<?php

declare(strict_types=1);

namespace App\Core\Addon;

/**
 * Parsed, immutable addon.json (Law 9). An add-on belongs to exactly one parent module and never to the core.
 */
final class AddonManifest
{
    public const CLASS_DECLARATIVE = 'declarative';
    public const CLASS_SIGNED_CODE = 'signed-code';
    public const CLASS_ISOLATED = 'isolated';

    /** Every class the manifest format knows. */
    public const CLASSES = [self::CLASS_DECLARATIVE, self::CLASS_SIGNED_CODE, self::CLASS_ISOLATED];

    /** Classes this core can install and run. The others are recognised and refused until their runtime exists. */
    public const SUPPORTED_CLASSES = [self::CLASS_DECLARATIVE];

    /**
     * @param list<string>          $permissions
     * @param array<string, string> $extensionPoints parent extension point => template path inside the package
     */
    public function __construct(
        public readonly string $dirName,
        public readonly string $name,
        public readonly string $version,
        public readonly string $parent,
        public readonly string $parentVersion,
        public readonly ?string $coreVersion,
        public readonly string $class,
        public readonly array $permissions,
        public readonly array $extensionPoints,
        public readonly string $description,
        public readonly string $author,
    ) {
    }

    public static function fromDirectory(string $addonDir): ?self
    {
        $file = rtrim($addonDir, '/\\').'/addon.json';
        if (!is_file($file)) {
            return null;
        }

        try {
            $data = json_decode((string) file_get_contents($file), true, 32, \JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        return \is_array($data) ? self::fromArray(basename(rtrim($addonDir, '/\\')), $data) : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(string $dirName, array $data): self
    {
        $points = [];
        foreach (\is_array($data['extension_points'] ?? null) ? $data['extension_points'] : [] as $point => $template) {
            if (\is_string($point) && \is_string($template)) {
                $points[$point] = $template;
            }
        }

        return new self(
            dirName: $dirName,
            name: self::str($data['name'] ?? null, $dirName),
            version: self::str($data['version'] ?? null, '0.0.0'),
            parent: self::str($data['parent'] ?? null, ''),
            parentVersion: self::str($data['parent_version'] ?? null, '*'),
            coreVersion: \is_string($data['core_version'] ?? null) ? $data['core_version'] : null,
            class: self::str($data['class'] ?? null, ''),
            permissions: array_values(array_filter(\is_array($data['permissions'] ?? null) ? $data['permissions'] : [], '\is_string')),
            extensionPoints: $points,
            description: self::str($data['description'] ?? null, ''),
            author: self::str($data['author'] ?? null, ''),
        );
    }

    private static function str(mixed $raw, string $fallback): string
    {
        return \is_string($raw) && $raw !== '' ? $raw : $fallback;
    }
}
