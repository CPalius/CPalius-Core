<?php

declare(strict_types=1);

namespace App\Core\Update;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * 2.7.1 retired the old /aacp/updates screen. Sites that crossed into 2.7.1 with the previous updater only had files
 * added and overwritten, so the old controller stayed on disk and kept serving the page. This removes it.
 */
final class RemoveRetiredUpdateScreenHook implements UpdateHookInterface
{
    private const OBSOLETE = [
        'cp-core/src/Controller/Admin/AACPUpdateController.php',
        'cp-core/templates/aacp/updates/index.html.twig',
        'cp-core/templates/aacp/updates',
        'cp-core/tests/Integration/AacpUpdateControllerTest.php',
    ];

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function id(): string
    {
        return 'core.2_7_2.remove_retired_update_screen';
    }

    public function version(): string
    {
        return '2.7.2';
    }

    public function description(): string
    {
        return 'Deletes the retired /aacp/updates screen that the previous updater left behind.';
    }

    public function run(): ?string
    {
        $removed = [];

        foreach (self::OBSOLETE as $relative) {
            $path = $this->projectDir.'/'.$relative;

            if (is_file($path) && @unlink($path)) {
                $removed[] = $relative;
            } elseif (is_dir($path) && @rmdir($path)) {
                $removed[] = $relative;
            }
        }

        return $removed === [] ? null : 'Removed: '.implode(', ', $removed);
    }
}
