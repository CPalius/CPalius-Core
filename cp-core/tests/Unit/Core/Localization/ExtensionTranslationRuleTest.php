<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Localization;

use App\Core\Addon\AddonPackageContract;
use App\Core\Theme\DependencyInjection\Compiler\ThemeTwigPathPass;
use App\Core\Theme\ThemePackageContract;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

/** Every module, theme and add-on ships its own catalogue, and the site loads it. */
final class ExtensionTranslationRuleTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/cp-trans-rule-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function write(string $path, string $contents = "a: b\n"): void
    {
        (new Filesystem())->dumpFile($this->dir.'/'.$path, $contents);
    }

    public function testAThemePackageWithoutAnEnglishCatalogueIsRefusedButStaysActivatable(): void
    {
        $this->write('demo/theme.json', '{"name":"Demo","version":"1.0.0"}');
        $this->write('demo/Resources/views/layout.html.twig', '<html></html>');

        self::assertSame([], ThemePackageContract::problems($this->dir.'/demo'));
        self::assertStringContainsString('English catalogue', implode(' ', ThemePackageContract::packageProblems($this->dir.'/demo')));

        $this->write('demo/Resources/translations/messages+intl-icu.en.yaml');

        self::assertSame([], ThemePackageContract::packageProblems($this->dir.'/demo'));
    }

    public function testAnAddonWithoutAnEnglishCatalogueIsRefused(): void
    {
        $this->write('ForumPolls/addon.json', '{"name":"ForumPolls","version":"1.0.0","parent":"Forum","class":"declarative"}');

        self::assertStringContainsString('English catalogue', implode(' ', AddonPackageContract::problems($this->dir.'/ForumPolls')));

        $this->write('ForumPolls/Resources/translations/messages.en.yaml');

        self::assertStringNotContainsString('English catalogue', implode(' ', AddonPackageContract::problems($this->dir.'/ForumPolls')));
    }

    public function testEveryThemeAndAddonCatalogueIsLoadedAndTheActiveThemeWins(): void
    {
        $this->write('cp-content/themes/cpalius-website/theme.json', '{"name":"A","version":"1.0.0"}');
        $this->write('cp-content/themes/zeta/theme.json', '{"name":"Z","version":"1.0.0"}');
        $this->write('cp-content/themes/cpalius-website/Resources/translations/messages.en.yaml');
        $this->write('cp-content/themes/zeta/Resources/translations/messages.en.yaml');
        $this->write('cp-content/addons/Forum/ForumPolls/Resources/translations/messages.en.yaml');

        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $this->dir);
        $container->setParameter('kernel.bundles', []);
        $container->register('translator.default', \stdClass::class)->setArguments([null, null, null, null, ['resource_files' => ['en' => ['core.yaml']]]]);

        (new ThemeTwigPathPass())->process($container);

        $files = array_map(
            fn (string $f): string => str_replace([str_replace('\\', '/', $this->dir).'/cp-content/', '/Resources/translations/messages.en.yaml'], '', str_replace('\\', '/', $f)),
            $container->getDefinition('translator.default')->getArgument(4)['resource_files']['en'],
        );

        // Later wins: add-ons, then other themes, then the active theme, then core.
        self::assertSame(['addons/Forum/ForumPolls', 'themes/zeta', 'themes/cpalius-website', 'core.yaml'], $files);
    }
}
