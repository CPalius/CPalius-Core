<?php

declare(strict_types=1);

namespace App\Core\Addon;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * {{ cp_addon_slot('forum.post.footer', {post_id: post.id}) }}: the one place a theme or module template hands a
 * slot to the add-ons. The output is already sandboxed and sanitised by AddonSlotRenderer, hence is_safe html.
 */
final class AddonSlotExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('cp_addon_slot', [AddonSlotRenderer::class, 'render'], ['is_safe' => ['html']]),
        ];
    }
}
