<?php

declare(strict_types=1);

namespace App\Core\Localization\Routing;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Config\Loader\LoaderResolverInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * A site with one active language has no language in its addresses: "/{_locale}/blog" is loaded as "/blog".
 *
 * Done where routes are loaded so that matching and URL generation agree without any module knowing about it.
 * With two or more languages the collection is returned untouched. The language list is a compile-time value,
 * so changing it needs a cache rebuild (the language screens do that).
 */
#[AsDecorator('routing.loader')]
final class SingleLocaleRouteLoader implements LoaderInterface
{
    private const PREFIX = '/{_locale}';

    /**
     * @param list<string> $locales
     */
    public function __construct(
        #[AutowireDecorated]
        private readonly LoaderInterface $inner,
        #[Autowire('%cpalius.locales%')]
        private readonly array $locales,
    ) {
    }

    public function load(mixed $resource, ?string $type = null): mixed
    {
        $collection = $this->inner->load($resource, $type);

        if ($collection instanceof RouteCollection && \count($this->locales) === 1) {
            self::unprefix($collection, $this->locales[0]);
        }

        return $collection;
    }

    public static function unprefix(RouteCollection $collection, string $locale): void
    {
        /** @var array<string, string> $taken path => name of the unprefixed route now answering it */
        $taken = [];
        /** @var array<string, true> $changed */
        $changed = [];
        /** @var array<string, Route> $catchAll */
        $catchAll = [];

        foreach ($collection->all() as $name => $route) {
            $path = $route->getPath();

            if ($path !== self::PREFIX && !str_starts_with($path, self::PREFIX.'/')) {
                continue;
            }

            $path = substr($path, \strlen(self::PREFIX)) ?: '/';
            $requirements = $route->getRequirements();
            unset($requirements['_locale']);
            $route->setPath($path)->setRequirements($requirements)->setDefault('_locale', $locale);

            $changed[$name] = true;
            $taken[rtrim($path, '/') ?: '/'] ??= $name;

            if (str_starts_with($path, '/{')) {
                $catchAll[$name] = $route;
            }
        }

        // "/{slug}" was fenced in by the language prefix; without it, every fixed address must be tried first.
        foreach ($catchAll as $name => $route) {
            $collection->remove($name);
            $collection->add($name, $route, -1000);
        }

        // Fixed addresses that only forwarded to the prefixed page ("/", "/blog") would now forward to themselves.
        // Their names stay usable as aliases.
        foreach ($collection->all() as $name => $route) {
            $path = rtrim($route->getPath(), '/') ?: '/';

            if (!isset($changed[$name]) && isset($taken[$path]) && !str_contains($path, '{')) {
                $collection->remove($name);
                $collection->addAlias($name, $taken[$path]);
            }
        }
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $this->inner->supports($resource, $type);
    }

    public function getResolver(): LoaderResolverInterface
    {
        return $this->inner->getResolver();
    }

    public function setResolver(LoaderResolverInterface $resolver): void
    {
        $this->inner->setResolver($resolver);
    }
}
