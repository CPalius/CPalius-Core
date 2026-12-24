<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Localization;

use App\Core\EventListener\InterfaceLocaleListener;
use App\Core\Localization\LocaleProvider;
use App\Entity\Locale;
use App\Entity\User;
use App\Repository\LocaleRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

#[CoversClass(InterfaceLocaleListener::class)]
#[CoversClass(LocaleProvider::class)]
final class InterfaceLocaleTest extends TestCase
{
    /** tr: closed to the public, open in the panel. en: both. de: public only. */
    private function provider(): LocaleProvider
    {
        $tr = (new Locale('tr', 'Turkish', 'Türkçe'))->setIsActive(false);
        $en = (new Locale('en', 'English', 'English'))->setIsDefault(true);
        $de = (new Locale('de', 'German', 'Deutsch'))->setIsInterface(false);

        $repository = $this->createStub(LocaleRepository::class);
        $repository->method('findUsable')->willReturn([$tr, $en, $de]);
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn (string $key, callable $load): mixed => $load($this->createStub(ItemInterface::class)));

        return new LocaleProvider($repository, $cache, 'en', 'en');
    }

    public function testContentAndInterfaceLanguagesAreSeparate(): void
    {
        $locales = $this->provider();

        self::assertSame(['en', 'de'], $locales->getCodes());
        self::assertSame(['tr', 'en'], $locales->getInterfaceCodes());
        self::assertFalse($locales->isSupported('tr'));
        self::assertSame('tr', $locales->resolveInterface('tr'));
        self::assertSame('en', $locales->resolveInterface('de'));
    }

    /** @return iterable<string, array{string, ?string, array<string, string>, string}> */
    public static function cases(): iterable
    {
        yield 'profile wins in the panel' => ['/aacp', 'tr', ['cp_ui_locale' => 'en'], 'tr'];
        yield 'member screen follows the profile' => ['/notifications', 'tr', [], 'tr'];
        yield 'sign-in screen' => ['/hesap/giris', null, ['cp_ui_locale' => 'tr'], 'tr'];
        yield 'private messages' => ['/mesajlar', 'tr', [], 'tr'];
        yield 'public page follows the member profile' => ['/en/blog', 'tr', [], 'tr'];
        yield 'public page ignores an anonymous cookie, its HTML is cached' => ['/en/blog', null, ['cp_ui_locale' => 'tr'], 'en'];
        yield 'public page without a preference keeps the content language' => ['/en/blog', '', ['cp_locale' => 'tr'], 'en'];
        yield 'anonymous visitor is not moved by the browser' => ['/account/register', null, [], 'en'];
        yield 'anonymous explicit choice is honoured' => ['/aacp', null, ['cp_ui_locale' => 'tr'], 'tr'];
        yield 'look-alike path is public' => ['/administrators', '', [], 'en'];
    }

    /** @param array<string, string> $cookies */
    #[DataProvider('cases')]
    public function testTranslatorLanguage(string $path, ?string $profile, array $cookies, string $expected): void
    {
        $tokens = new TokenStorage();
        if ($profile !== null) {
            $user = new User('a@example.test');
            $user->setDataValue('locale', $profile);
            $tokens->setToken(new UsernamePasswordToken($user, 'main'));
        }

        $request = Request::create('https://example.test'.$path, 'GET', [], $cookies, [], ['HTTP_ACCEPT_LANGUAGE' => 'tr']);
        $request->setLocale('en');
        $stack = new RequestStack();
        $stack->push($request);
        $translator = new Translator('en');

        (new InterfaceLocaleListener($this->provider(), $translator, $tokens, $stack))
            ->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        self::assertSame($expected, $translator->getLocale());
        self::assertSame('en', $request->getLocale(), 'the request keeps the content language: routes and queries depend on it');
    }
}
