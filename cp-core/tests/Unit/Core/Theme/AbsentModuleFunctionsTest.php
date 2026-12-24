<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Theme;

use App\Core\Theme\Twig\AbsentModuleFunctions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Loader\ArrayLoader;

#[CoversClass(AbsentModuleFunctions::class)]
final class AbsentModuleFunctionsTest extends TestCase
{
    private function render(string $template): string
    {
        $twig = new Environment(new ArrayLoader(['t' => $template]));
        $twig->registerUndefinedFunctionCallback([AbsentModuleFunctions::class, 'resolve']);

        return $twig->render('t');
    }

    public function testAThemeStillRendersWhenAModuleItCallsIsNotInstalled(): void
    {
        self::assertSame('empty||0', $this->render("{% for i in cp_menu('header') %}x{% else %}empty{% endfor %}|{{ cp_widget_area('side') }}|{{ cp_unread()|default(0) }}"));
    }

    public function testAnyOtherUnknownFunctionIsStillAnError(): void
    {
        $this->expectException(SyntaxError::class);
        $this->render('{{ pathh("x") }}');
    }
}
