<?php

declare(strict_types=1);

namespace App\Core\Admin;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Lets a module put its own screens first in the Studio sidebar and fold everything else into one closed menu.
 *
 * Softer than claiming the whole panel (StudioShell): nothing is hidden, the other items are one click away under a
 * single heading. The module decides when that applies, so the sidebar goes back to normal the moment the module (or
 * the theme it belongs with) is switched off.
 *
 * Tagged on the interface for the same reason as StudioShellBrandingInterface: a module services.yaml never sees the
 * core _instanceof block.
 */
#[AutoconfigureTag('cpalius.studio_menu_focus')]
interface StudioMenuFocusInterface
{
    /**
     * Null while the focus does not apply. Otherwise:
     *  - pin: route names of top-level menu items to list right under the overview, in this order
     *  - more_label: translation key of the folded menu
     *  - more_icon: icon name of the folded menu
     *  - open: optional, true to keep the pinned menus expanded
     *
     * @return array{pin: list<string>, more_label: string, more_icon: string, open?: bool}|null
     */
    public function focus(): ?array;
}
