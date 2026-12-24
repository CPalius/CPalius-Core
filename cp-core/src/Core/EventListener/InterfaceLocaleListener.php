<?php

declare(strict_types=1);

namespace App\Core\EventListener;

use App\Core\Localization\LocaleProvider;
use App\Core\Localization\Service\UserLocaleResolver;
use App\Entity\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Panels, member screens and a member's view of public pages are translated into the reader's interface language.
 *
 * Only the translator changes. The request locale stays the content language, because routes are
 * compiled for content languages and content queries filter by it: a Turkish panel on an
 * English-only site must still link to and list English pages.
 *
 * Order: account preference, cp_ui_locale cookie, then on panel and member screens only cp_locale cookie
 * and browser. A visitor who is not signed in moves only by their own cookie and never on a public page:
 * that HTML is cached by URL and would be served to everyone.
 */
final class InterfaceLocaleListener implements EventSubscriberInterface
{
    public const COOKIE_NAME = 'cp_ui_locale';

    private const PANEL_PATTERN = '#^/(?:aacp|admin)(?:/|$)#';
    private const MEMBER_PATTERN = '#^/(?:account|hesap|messages|mesajlar|notifications|login)(?:/|$)#';

    public function __construct(
        private readonly LocaleProvider $localeProvider,
        private readonly TranslatorInterface $translator,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly RequestStack $requestStack,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the firewall (8) so the account is known, and after LocaleAwareListener (15).
            KernelEvents::REQUEST => ['onKernelRequest', 7],
            // LocaleAwareListener (-15) restores the parent's content locale after a sub-request.
            KernelEvents::FINISH_REQUEST => ['onKernelFinishRequest', -20],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $this->apply();
    }

    public function onKernelFinishRequest(FinishRequestEvent $event): void
    {
        if ($this->requestStack->getParentRequest() !== null) {
            $this->apply();
        }
    }

    private function apply(): void
    {
        $request = $this->requestStack->getMainRequest();

        if ($request === null || !$this->translator instanceof LocaleAwareInterface) {
            return;
        }

        $locale = $this->resolve($request);

        if ($locale !== null) {
            $this->translator->setLocale($locale);
        }
    }

    private function resolve(Request $request): ?string
    {
        $path = $request->getPathInfo();
        $panel = preg_match(self::PANEL_PATTERN, $path) === 1;

        $public = !$panel && preg_match(self::MEMBER_PATTERN, $path) !== 1;
        $user = $this->tokenStorage->getToken()?->getUser();

        if ($public && !$user instanceof User) {
            return null;
        }


        $candidates = [$user instanceof User ? $user->getDataValue(UserLocaleResolver::DATA_KEY) : null];
        $candidates[] = $request->cookies->get(self::COOKIE_NAME);

        if (!$public && $user instanceof User) {
            $candidates[] = $request->cookies->get(LocaleListener::COOKIE_NAME);
            $candidates[] = $request->getPreferredLanguage($this->localeProvider->getInterfaceCodes());
        }

        foreach ($candidates as $candidate) {
            if (\is_string($candidate) && $this->localeProvider->isInterfaceSupported($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
