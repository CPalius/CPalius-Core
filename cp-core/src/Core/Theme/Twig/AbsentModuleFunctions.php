<?php

declare(strict_types=1);

namespace App\Core\Theme\Twig;

use Twig\TwigFunction;

/**
 * A theme may call functions that a module provides. The core installs without any module, so such a
 * call has to yield nothing instead of failing the whole page.
 *
 * shortcut: every unknown cp_* name is treated this way, so a typo in one is silent; keep a declared
 * list per theme if that starts to hurt.
 */
final class AbsentModuleFunctions
{
    public static function resolve(string $name): TwigFunction|false
    {
        return str_starts_with($name, 'cp_') ? new TwigFunction($name, self::nothing(...)) : false;
    }

    public static function nothing(mixed ...$arguments): null
    {
        return null;
    }
}
