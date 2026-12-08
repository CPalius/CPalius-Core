<?php

declare(strict_types=1);

namespace App\Core\Localization\Routing;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * With one active language, an old "/tr/..." address moves to the same address without the prefix.
 */
#[AsEventListener(event: 'kernel.request', priority: 33)]
final class SingleLocaleRedirectListener
{
    /**
     * @param list<string> $locales
     */
    public function __construct(
        #[Autowire('%cpalius.locales%')]
        private readonly array $locales,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || \count($this->locales) !== 1) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();
        $prefix = '/'.$this->locales[0];

        if ($path !== $prefix && !str_starts_with($path, $prefix.'/')) {
            return;
        }

        // Leading slashes and backslashes are dropped: "/tr//evil.example" must stay on this site.
        $target = $request->getBaseUrl().'/'.ltrim(substr($path, \strlen($prefix)), '/\\');
        $query = $request->getQueryString();

        $response = new RedirectResponse($target.($query !== null ? '?'.$query : ''), $request->isMethodSafe() ? 301 : 308);
        // Not cached by browsers: adding a second language brings the prefix back.
        $response->headers->set('Cache-Control', 'no-store');
        $event->setResponse($response);
    }
}
