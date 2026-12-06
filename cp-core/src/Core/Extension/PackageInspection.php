<?php

declare(strict_types=1);

namespace App\Core\Extension;

/**
 * The verdict of PackageInspector on one uploaded module or theme ZIP.
 *
 * Errors block the package; warnings are shown to the reviewer and the author but do not.
 * "name" and "version" are only trustworthy when ok() is true.
 */
final readonly class PackageInspection
{
    /**
     * @param list<string>               $errors
     * @param list<string>               $warnings
     * @param array<string, mixed>       $manifest
     * @param list<array<string, mixed>> $findings static-scan findings of every severity
     */
    public function __construct(
        public string $type,
        public string $name,
        public string $version,
        public array $manifest,
        public string $sha256,
        public int $size,
        public array $errors,
        public array $warnings,
        public array $findings = [],
    ) {
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }

    /**
     * @param list<string> $errors
     */
    public static function rejected(string $type, array $errors, string $sha256 = '', int $size = 0): self
    {
        return new self($type, '', '', [], $sha256, $size, $errors, []);
    }
}
