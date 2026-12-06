<?php

declare(strict_types=1);

namespace App\Core\Addon;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Extension\RuntimeExtensionInterface;
use Twig\Extension\SandboxExtension;
use Twig\Loader\FilesystemLoader;
use Twig\Sandbox\SecurityPolicy;

/**
 * Runs the templates of enabled declarative add-ons inside a parent's slot: {{ cp_addon_slot('forum.post.footer', {...}) }}.
 *
 * Security first (Law 0.1), in layers, none of which trusts the package contract alone:
 *  1. Sandboxed Twig: only a short list of tags, filters and functions; no method calls, no property access on
 *     objects, no includes. The template only sees plain data the parent passed (objects are dropped here).
 *  2. The HTML that comes out is sanitised again (scripts, handlers, unsafe URL schemes, forms and frames removed).
 *  3. A fault never reaches the page: any Throwable gives an empty slot and a strike; repeated strikes switch the
 *     add-on off by themselves.
 *
 * Performance second: nothing happens when no add-on fills the slot (one array lookup); output is cached per
 * add-on version and context; the add-ons of one request share a time budget, and an add-on that does not fit
 * is skipped, never waited for.
 */
final class AddonSlotRenderer implements RuntimeExtensionInterface
{
    /** Time all add-on renders of one request may take together, in milliseconds. */
    private const REQUEST_BUDGET_MS = 50.0;
    /** One uncached render slower than this counts as a strike. */
    private const SLOW_MS = 100.0;
    private const CACHE_TTL = 300;
    private const MAX_DEPTH = 3;
    private const MAX_ITEMS = 100;
    private const MAX_STRING = 4000;

    private const ALLOWED_TAGS = ['if', 'for', 'set', 'apply'];
    private const ALLOWED_FILTERS = ['escape', 'e', 'upper', 'lower', 'capitalize', 'title', 'trim', 'length', 'default', 'join', 'first', 'last', 'slice', 'number_format', 'date', 'striptags', 'nl2br', 'format', 'replace', 'abs', 'round', 'keys', 'reverse', 'split'];
    private const ALLOWED_FUNCTIONS = ['max', 'min'];
    private const ALLOWED_TESTS = ['defined', 'empty', 'null', 'even', 'odd', 'iterable'];

    private float $spentMs = 0.0;
    private ?HtmlSanitizer $sanitizer = null;

    /** @var array<string, Environment> */
    private array $environments = [];

    public function __construct(
        private readonly AddonSlotIndex $index,
        private readonly AddonRegistry $registry,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly RequestStack $requestStack,
        private readonly string $projectDir,
    ) {
    }

    /**
     * @param array<string, mixed> $context plain data for the add-ons; anything that is not a scalar, a list or a map is dropped
     */
    public function render(string $point, array $context = []): string
    {
        if (preg_match('/^[a-z][a-z0-9_.]{1,63}$/', $point) !== 1) {
            return '';
        }

        try {
            $entries = $this->index->forPoint($point);
        } catch (\Throwable $e) {
            $this->logger->warning('Add-on slot index could not be read.', ['exception' => $e->getMessage()]);

            return '';
        }

        if ($entries === []) {
            return '';
        }

        $locale = $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en';
        $data = $this->plain($context, 0);
        $hash = sha1((string) json_encode($data));
        $out = '';

        foreach ($entries as $entry) {
            $key = 'addon_slot.'.sha1($entry['parent'].'|'.$entry['name'].'|'.$entry['version'].'|'.$point.'|'.$locale.'|'.$hash);

            try {
                $item = $this->cache->getItem($key);
                if ($item->isHit()) {
                    $out .= (string) $item->get();
                    continue;
                }
            } catch (\Throwable) {
                $item = null;
            }

            // Out of time for this request: skip the add-on rather than make the page wait for it.
            if ($this->spentMs >= self::REQUEST_BUDGET_MS) {
                continue;
            }

            $html = $this->renderOne($entry, $point, $data, $locale);
            if ($html === null) {
                continue;
            }

            if ($item !== null) {
                try {
                    $this->cache->save($item->set($html)->expiresAfter(self::CACHE_TTL));
                } catch (\Throwable) {
                    // A cache that cannot store is only slower.
                }
            }

            $out .= $html;
        }

        return $out;
    }

    /**
     * Install-time trial: renders every template once inside the sandbox, without any cache, so a template that
     * uses something the sandbox refuses is turned away before it is ever installed.
     *
     * @param array<string, string> $templates slot => template path inside $dir
     *
     * @return list<string> problems, empty when every template runs
     */
    public function check(string $dir, array $templates): array
    {
        $problems = [];
        $twig = $this->sandboxedEnvironment($dir, false);

        foreach ($templates as $slot => $template) {
            try {
                $twig->render($template, ['cp' => ['locale' => 'en', 'addon' => 'check', 'version' => '0', 'slot' => $slot]]);
            } catch (\Throwable $e) {
                $problems[] = sprintf('Template "%s" does not run in the add-on sandbox: %s', $template, $e->getMessage());
            }
        }

        return $problems;
    }

    /**
     * Compiles an installed add-on's templates once, so the first visitor does not pay for it (and a slow cold
     * start is never mistaken for a fault).
     */
    public function warm(string $parent, string $name): void
    {
        try {
            $dir = $this->index->addonDir($parent, $name);
            $manifest = AddonManifest::fromDirectory($dir);
            if ($manifest === null) {
                return;
            }
            $twig = $this->environment($parent, $name, $dir);
            foreach ($manifest->extensionPoints as $template) {
                $twig->load($template);
            }
        } catch (\Throwable) {
            // A template that fails here fails (and is struck) when it is rendered.
        }
    }

    /**
     * @param array{parent: string, name: string, version: string, template: string} $entry
     * @param array<string, mixed>                                                   $data
     *
     * @return string|null null when the add-on failed (it already got a strike)
     */
    private function renderOne(array $entry, string $point, array $data, string $locale): ?string
    {
        $started = hrtime(true);

        try {
            $dir = $this->index->addonDir($entry['parent'], $entry['name']);
            if (!is_file($dir.'/'.$entry['template'])) {
                throw new \RuntimeException('template missing');
            }

            $variables = $data;
            $variables['cp'] = ['locale' => $locale, 'addon' => $entry['name'], 'version' => $entry['version'], 'slot' => $point];
            $html = $this->environment($entry['parent'], $entry['name'], $dir)->render($entry['template'], $variables);
            $html = $this->sanitizer()->sanitize($html);
        } catch (\Throwable $e) {
            $this->logger->warning('Add-on slot render failed; the slot stays empty.', ['addon' => $entry['name'], 'slot' => $point, 'exception' => $e->getMessage()]);
            $this->fault($entry);

            return null;
        } finally {
            $elapsed = (hrtime(true) - $started) / 1e6;
            $this->spentMs += $elapsed;
        }

        if ($elapsed > self::SLOW_MS) {
            $this->logger->warning('Add-on slot render was slow.', ['addon' => $entry['name'], 'slot' => $point, 'ms' => round($elapsed)]);
            $this->fault($entry);
        }

        return $html;
    }

    /**
     * @param array{parent: string, name: string, version: string, template: string} $entry
     */
    private function fault(array $entry): void
    {
        try {
            if ($this->registry->strike($entry['parent'], $entry['name'])) {
                $this->index->invalidate();
                $this->logger->error('Add-on switched off after repeated faults.', ['addon' => $entry['name']]);
            }
        } catch (\Throwable) {
            // Recording a fault must never become a fault.
        }
    }

    private function environment(string $parent, string $name, string $dir): Environment
    {
        $key = $parent.'/'.$name;
        if (isset($this->environments[$key])) {
            return $this->environments[$key];
        }

        return $this->environments[$key] = $this->sandboxedEnvironment($dir, $this->projectDir.'/cp-core/var/cache/addon_twig/'.$parent.'/'.$name);
    }

    private function sandboxedEnvironment(string $dir, string|false $cache): Environment
    {
        $twig = new Environment(new FilesystemLoader($dir), [
            'autoescape' => 'html',
            'strict_variables' => false,
            'cache' => $cache,
            'auto_reload' => true,
        ]);
        $twig->addExtension(new SandboxExtension(new SecurityPolicy(self::ALLOWED_TAGS, self::ALLOWED_FILTERS, [], [], self::ALLOWED_FUNCTIONS, self::ALLOWED_TESTS), true));

        return $twig;
    }

    private function sanitizer(): HtmlSanitizer
    {
        return $this->sanitizer ??= new HtmlSanitizer(
            (new HtmlSanitizerConfig())
                ->allowSafeElements()
                ->allowRelativeLinks()
                ->allowRelativeMedias()
                // No remote images or media: an add-on must not make visitors' browsers contact a third party.
                ->allowLinkSchemes(['https', 'mailto'])
                ->allowMediaSchemes([])
                ->allowAttribute('class', '*')
                ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
                ->withMaxInputLength(200000),
        );
    }

    /**
     * Reduces whatever the parent passed to plain data a sandboxed template can read: scalars, lists and maps.
     * Entities, services and closures never cross into an add-on.
     *
     * @param array<mixed> $value
     *
     * @return array<string, mixed>
     */
    private function plain(array $value, int $depth): array
    {
        $out = [];

        foreach (\array_slice($value, 0, self::MAX_ITEMS, true) as $key => $item) {
            if (\is_string($key) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
                continue;
            }
            if ($key === 'cp') {
                continue;
            }

            if (\is_scalar($item) || $item === null) {
                $out[$key] = \is_string($item) ? mb_substr($item, 0, self::MAX_STRING) : $item;
            } elseif ($item instanceof \Stringable) {
                $out[$key] = mb_substr((string) $item, 0, self::MAX_STRING);
            } elseif (\is_array($item) && $depth < self::MAX_DEPTH) {
                $out[$key] = $this->plain($item, $depth + 1);
            }
        }

        return $out;
    }
}
