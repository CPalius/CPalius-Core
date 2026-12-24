<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Localization;

use App\Core\Localization\LocaleProvider;
use App\Core\Module\ModuleContributionCatalog;
use App\Entity\Locale;
use App\Repository\LocaleRepository;
use App\Repository\NodeRepository;
use Modules\Menu\Entity\Menu;
use Modules\Menu\Entity\MenuItem;
use Modules\Menu\Repository\MenuItemRepository;
use Modules\Menu\Repository\MenuRepository;
use Modules\Menu\Twig\FrontMenuRuntime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\Translator;

#[CoversClass(FrontMenuRuntime::class)]
final class FrontMenuInterfaceLabelTest extends TestCase
{
    public function testLabelsFollowTheReaderWhileLinksStayInTheContentLanguage(): void
    {
        $menu = new Menu('Header', 'header');
        $en = new MenuItem($menu, 'Shop', 'en');
        $en->setUrl('/en/shop');
        $tr = new MenuItem($menu, 'Mağaza', 'tr');
        $tr->setUrl('/tr/magaza');
        $tr->joinTranslationGroup($en->ensureTranslationGroup());
        $only = new MenuItem($menu, 'Blog', 'en');
        $only->setUrl('/en/blog');

        foreach ([$en, $tr, $only] as $id => $item) {
            (new \ReflectionProperty(MenuItem::class, 'id'))->setValue($item, $id + 1);
        }

        $menus = $this->createStub(MenuRepository::class);
        $menus->method('findOneByIdentifier')->willReturn($menu);
        $items = $this->createStub(MenuItemRepository::class);
        $items->method('findAllByMenu')->willReturn([$en, $tr, $only]);
        $nodes = $this->createStub(NodeRepository::class);
        $nodes->method('findByIdsIndexed')->willReturn([]);
        $locales = $this->createStub(LocaleRepository::class);
        $locales->method('findUsable')->willReturn([
            (new Locale('en', 'English', 'English'))->setIsDefault(true),
            (new Locale('tr', 'Turkish', 'Türkçe'))->setIsActive(false),
        ]);

        $translator = new Translator('tr');
        $cache = new ArrayAdapter();
        $locales = new LocaleProvider($locales, new ArrayAdapter(), 'en', 'en');
        $runtime = new FrontMenuRuntime(
            new \App\Core\Localization\ContentScope($this->createStub(\App\Core\Settings\SettingsRegistry::class), $locales),
            $menus,
            $items,
            $nodes,
            $cache,
            new RequestStack(),
            $locales,
            $this->createStub(UrlGeneratorInterface::class),
            new ModuleContributionCatalog(),
            $translator,
        );

        $turkish = $runtime->render('header', 'en');
        self::assertSame(['Mağaza', 'Blog'], array_column($turkish, 'label'));
        self::assertSame(['/shop', '/blog'], array_column($turkish, 'url'), 'one content language: no prefix');

        // The same cached tree must not carry one reader's language to the next.
        $translator->setLocale('en');
        self::assertSame(['Shop', 'Blog'], array_column($runtime->render('header', 'en'), 'label'));
    }
}
