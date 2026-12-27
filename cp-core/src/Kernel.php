<?php

declare(strict_types=1);

namespace App;

use App\Core\Api\DependencyInjection\Compiler\ApiRegistrationPass;
use App\Core\Cron\DependencyInjection\Compiler\CronCommandRegistrationPass;
use App\Core\Cron\DependencyInjection\Compiler\CronRegistrationPass;
use App\Core\DependencyInjection\Compiler\TailwindVarDirPass;
use App\Core\Display\DependencyInjection\Compiler\ViewModeRegistrationPass;
use App\Core\Entity\DependencyInjection\Compiler\EntityTypeRegistrationPass;
use App\Core\Field\DependencyInjection\Compiler\FieldTypeRegistrationPass;
use App\Core\Hook\DependencyInjection\Compiler\HookRegistrationPass;
use App\Core\Localization\DependencyInjection\Compiler\LocalesPatternPass;
use App\Core\Menu\DependencyInjection\Compiler\AdminMenuRegistrationPass;
use App\Core\Module\DependencyInjection\Compiler\ModuleContributionPass;
use App\Core\Module\DependencyInjection\Compiler\ModuleDoctrineListenerGuardPass;
use App\Core\Module\DependencyInjection\Compiler\ModuleEventListenerGuardPass;
use App\Core\Module\DependencyInjection\Compiler\ModuleMigrationsPass;
use App\Core\Module\ModuleEntityMappingResolver;
use App\Core\Module\CompileFailureAttributor;
use App\Core\Module\ModuleQuarantineStore;
use App\Core\Module\ModuleRegistry;
use App\Core\Resource\DependencyInjection\Compiler\ResourceRegistrationPass;
use App\Core\Routing\PanelPaths;
use App\Core\Security\DependencyInjection\Compiler\CapabilityRegistrationPass;
use App\Core\Settings\DependencyInjection\Compiler\SettingsRegistrationPass;
use App\Core\TextFormat\DependencyInjection\Compiler\TextFormatRegistrationPass;
use App\Core\Theme\DependencyInjection\Compiler\ThemeTwigPathPass;
use App\Core\Token\DependencyInjection\Compiler\TokenTypeRegistrationPass;
use App\Core\Webhook\DependencyInjection\Compiler\InboundWebhookHandlerPass;
use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * The Modules\ PSR-4 root covers only cp-content/modules/ bundles.
     * Boot failures there are quarantined; core bundle errors are never swallowed.
     */
    private const MODULE_NAMESPACE_PREFIX = 'Modules\\';

    public function getProjectDir(): string
    {
        // cp-core/src/Kernel.php -> cp-core/src -> cp-core -> project root
        return \dirname(__DIR__, 2);
    }

    /**
     * Manifesto Law 2.1: core bundles come from bundles.php; healthy module
     * bundles are added from active_modules.php via ModuleRegistry.
     * ModuleRegistry is instantiated directly — the container is not built yet.
     */
    public function registerBundles(): iterable
    {
        $bundlesPath = $this->getConfigDir().'/bundles.php';

        if (is_file($bundlesPath)) {
            $contents = require $bundlesPath;
            foreach ($contents as $class => $envs) {
                if ($envs[$this->environment] ?? $envs['all'] ?? false) {
                    yield new $class();
                }
            }
        }

        $moduleRegistry = new ModuleRegistry(
            activeModulesFile: $this->getConfigDir().'/active_modules.php',
            quarantineLogFile: $this->getProjectDir().'/cp-core/var/log/module_quarantine.log',
            modulesDir: $this->getProjectDir().'/cp-content/modules',
        );

        foreach ($moduleRegistry->getHealthyModuleBundles() as $moduleClass) {
            yield new $moduleClass();
        }
    }

    public function getConfigDir(): string
    {
        return $this->getProjectDir().'/cp-core/config';
    }

    public function getCacheDir(): string
    {
        return self::resolveCacheDir($this->getProjectDir(), $this->environment);
    }

    /**
     * Module dry-run lint points this at a throwaway directory via
     * CPALIUS_CACHE_DIR so `cache:clear --no-warmup` never deletes the live
     * container a request is still requiring (the ContainerXxx/getY.php miss).
     */
    public static function resolveCacheDir(string $projectDir, string $environment): string
    {
        $raw = $_SERVER['CPALIUS_CACHE_DIR'] ?? $_ENV['CPALIUS_CACHE_DIR'] ?? getenv('CPALIUS_CACHE_DIR');
        if (\is_string($raw) && $raw !== '') {
            return $raw;
        }

        $base = $projectDir.'/cp-core/var/cache/'.$environment;
        // Blue/green: after a module toggle the new container is compiled in <env>-<slot> by a
        // background process, and this pointer flips only once it is warm. No request ever waits for a compile.
        $slot = is_file($base.'.active') ? trim((string) @file_get_contents($base.'.active')) : '';

        return preg_match('/^[a-z0-9]{4,16}$/', $slot) === 1 && is_dir($base.'-'.$slot) ? $base.'-'.$slot : $base;
    }

    public function getLogDir(): string
    {
        return $this->getProjectDir().'/cp-core/var/log';
    }

    /**
     * The inbound half of PanelPaths: operator-chosen panel addresses are turned back into /admin, /aacp
     * and /login before routing, the firewall or any listener sees the request.
     */
    public function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST, bool $catch = true): Response
    {
        if ($type === HttpKernelInterface::MAIN_REQUEST && ($map = PanelPaths::map()) !== []) {
            $request = $this->internalRequest($request, $map);
        }

        return parent::handle($request, $type, $catch);
    }

    /** @param array<string, string> $map */
    private function internalRequest(Request $request, array $map): Request
    {
        $base = $request->getBaseUrl();
        $uri = $request->getRequestUri();
        $server = $request->server->all();
        $server['REQUEST_URI'] = PanelPaths::toInternal($uri, $base, $map);

        // Listeners that return the visitor to the referring panel page compare it against internal paths.
        $referer = (string) ($server['HTTP_REFERER'] ?? '');
        $origin = $request->getSchemeAndHttpHost();
        if (str_starts_with($referer, $origin.'/')) {
            $path = substr($referer, \strlen($origin));
            $internal = PanelPaths::toInternal($path, $base, $map);
            $server['HTTP_REFERER'] = $origin.($internal === $base.PanelPaths::HIDDEN ? $path : $internal);
        }

        if ($server['REQUEST_URI'] === $uri && ($server['HTTP_REFERER'] ?? '') === $referer) {
            return $request;
        }

        // duplicate() resets the cached path info; the headers are rebuilt from the new server bag.
        return $request->duplicate(server: $server);
    }

    /**
     * Parent boot() fails the whole app on any bundle error. Only Modules\
     * bundle boot failures are quarantined; core bundles still propagate errors.
     */
    public function boot(): void
    {
        if ($this->booted) {
            // Already booted: use parent short-circuit (services_resetter, etc.).
            parent::boot();

            return;
        }

        if (!$this->container) {
            // BaseKernel::preBoot() is private; run initializeBundles +
            // initializeContainer ourselves. Core errors still propagate.
            $this->initializeBundles();
            $this->initializeContainer();
        }

        foreach ($this->getBundles() as $bundle) {
            $bundle->setContainer($this->container);

            if (!str_starts_with($bundle::class, self::MODULE_NAMESPACE_PREFIX)) {
                $bundle->boot();
                continue;
            }

            try {
                $bundle->boot();
            } catch (\Throwable $e) {
                $this->quarantineModuleAtRuntime($bundle::class, $e);
            }
        }

        $this->booted = true;
    }

    /**
     * Core never dies: a module whose code breaks the container build (an autowiring error, a missing class in a
     * constructor, a bad service definition) is compile-time damage no runtime guard can catch, and it would take
     * every request down, the admin panels included. Here the failed build is attributed to the module(s) it
     * names, those are switched off (ModuleQuarantineStore, shown as quarantined with the reason) and the build is
     * retried, so the site comes back without them instead of staying down.
     *
     * Lint and pre-flight runs set CPALIUS_NO_SELFHEAL=1: they exist to FAIL on a bad module, not to hide it.
     */
    protected function initializeContainer(): void
    {
        $blockedNow = [];

        for ($attempt = 0;; ++$attempt) {
            try {
                parent::initializeContainer();

                return;
            } catch (\Throwable $e) {
                $healed = $attempt < 4 ? $this->blockBrokenModules($e) : [];

                if ($healed === []) {
                    // Not a module's fault (or nothing left to switch off): a real core failure stays loud, and the
                    // blocks made while trying to heal it are withdrawn so a core bug does not cost the modules.
                    $store = new ModuleQuarantineStore($this->getProjectDir());
                    foreach ($blockedNow as $class) {
                        $store->release($class);
                    }

                    throw $e;
                }

                array_push($blockedNow, ...$healed);
                $this->initializeBundles();
            }
        }
    }

    /**
     * @return list<string> the module classes switched off
     */
    private function blockBrokenModules(\Throwable $e): array
    {
        $flag = $_SERVER['CPALIUS_NO_SELFHEAL'] ?? $_ENV['CPALIUS_NO_SELFHEAL'] ?? getenv('CPALIUS_NO_SELFHEAL');
        if ($flag === '1' || CompileFailureAttributor::isEnvironmentFailure($e)) {
            return [];
        }

        $active = [];
        foreach ($this->bundles as $bundle) {
            if (str_starts_with($bundle::class, self::MODULE_NAMESPACE_PREFIX)) {
                $active[] = $bundle::class;
            }
        }
        if ($active === []) {
            return [];
        }

        // An error that names no module cannot be pinned on one: the build is retried without all of them, and
        // the blocks stay only if that makes it compile.
        $culprits = CompileFailureAttributor::culprits($e, $active) ?: $active;
        $store = new ModuleQuarantineStore($this->getProjectDir());
        $reason = trim((string) strtok(preg_replace('/\x1b\[[0-9;]*m/', '', $e->getMessage()) ?? $e->getMessage(), "\n"));

        foreach ($culprits as $class) {
            $store->block($class, $reason);
            $this->quarantineModuleAtRuntime($class, new \RuntimeException('container build failed, module switched off: '.$reason));
        }

        return array_values($culprits);
    }

    /**
     * Loads each bundle's Resources/config/services.yaml when present.
     * Broken module YAML is quarantined so other modules and compilation continue.
     */
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $this->registerActiveModuleDoctrineMappings($container);

        $container->addCompilerPass(new TailwindVarDirPass());

        // After Symfony's TranslatorPass (-32): a switched-off module's translation format must not 500 the site.
        $container->addCompilerPass(new \App\Core\Localization\DependencyInjection\Compiler\UnloadableTranslationPass(), priority: -33);

        // Phase 3: %cpalius.locales_pattern% must exist before routes reference it.
        $container->addCompilerPass(new LocalesPatternPass(), priority: 100);

        // Phase 6: theme Twig namespaces and module migration directories are both
        // compile-time concerns, resolved before the registration passes below.
        $container->addCompilerPass(new ThemeTwigPathPass(), priority: 90);
        $container->addCompilerPass(new ModuleMigrationsPass(), priority: 90);
        $container->addCompilerPass(new ModuleContributionPass(), priority: 90);

        // ResourceRegistrationPass must run before CapabilityRegistrationPass (Law 4.2).
        $container->addCompilerPass(new ResourceRegistrationPass(), priority: 10);
        $container->addCompilerPass(new CapabilityRegistrationPass(), priority: 0);

        // Menu and settings passes are independent; same priority is fine.
        $container->addCompilerPass(new AdminMenuRegistrationPass(), priority: 10);
        $container->addCompilerPass(new SettingsRegistrationPass(), priority: 10);
        $container->addCompilerPass(new CronCommandRegistrationPass(), priority: 10);
        $container->addCompilerPass(new ViewModeRegistrationPass(), priority: 10);
        $container->addCompilerPass(new TokenTypeRegistrationPass(), priority: 10);
        $container->addCompilerPass(new TextFormatRegistrationPass(), priority: 10);

        // HookRegistrationPass needs default priority: after autowire, before removing.
        $container->addCompilerPass(new HookRegistrationPass());
        // Must run before FrameworkBundle's RegisterListenersPass (TYPE_BEFORE_REMOVING,
        // a later stage than this pass's default TYPE_BEFORE_OPTIMIZATION) so the
        // original module tags are already replaced by the time it reads them.
        $container->addCompilerPass(new ModuleEventListenerGuardPass());
        // Priority 10, not the default 0: must run before Symfony\Bridge\Doctrine's
        // RegisterEventListenersAndSubscribersPass (added by DoctrineBundle at the same
        // TYPE_BEFORE_OPTIMIZATION stage, priority 0) actually wires the tagged services
        // into Doctrine's EventManager.
        $container->addCompilerPass(new ModuleDoctrineListenerGuardPass(), priority: 10);
        $container->addCompilerPass(new ApiRegistrationPass());
        $container->addCompilerPass(new CronRegistrationPass());

        // Collects #[CpEntityType] classes (core + modules) into EntityTypeRegistry.
        // Runs before the field pass so the field layer can trust the type list.
        $container->addCompilerPass(new EntityTypeRegistrationPass());

        // Collects #[CpFieldType] classes (core + modules) into FieldTypeRegistry.
        $container->addCompilerPass(new FieldTypeRegistrationPass());

        // Maps registered inbound webhook endpoint ids to their module handler
        // services for InboundWebhookJobHandler. Runs after autowiring.
        $container->addCompilerPass(new InboundWebhookHandlerPass());

        foreach ($this->getBundles() as $bundle) {
            $servicesFile = $bundle->getPath().'/Resources/config/services.yaml';

            if (!is_file($servicesFile)) {
                continue;
            }

            if (!str_starts_with($bundle::class, self::MODULE_NAMESPACE_PREFIX)) {
                // Core services.yaml errors are real core failures — do not quarantine.
                $this->loadBundleServices($container, $servicesFile);
                continue;
            }

            try {
                $this->loadBundleServices($container, $servicesFile);
            } catch (\Throwable $e) {
                $this->quarantineModuleAtRuntime($bundle::class, $e);
            }
        }
    }

    private function loadBundleServices(ContainerBuilder $container, string $servicesFile): void
    {
        $loader = new YamlFileLoader($container, new FileLocator(\dirname($servicesFile)));
        $loader->load(\basename($servicesFile));
    }

    /**
     * Registers Doctrine attribute mappings for healthy modules with an Entity/ dir.
     * Disabled modules get neither mapping nor services.
     */
    private function registerActiveModuleDoctrineMappings(ContainerBuilder $container): void
    {
        $moduleRegistry = new ModuleRegistry(
            activeModulesFile: $this->getConfigDir().'/active_modules.php',
            quarantineLogFile: $this->getProjectDir().'/cp-core/var/log/module_quarantine.log',
            modulesDir: $this->getProjectDir().'/cp-content/modules',
        );

        foreach (ModuleEntityMappingResolver::resolveMany($moduleRegistry->getHealthyModuleBundles()) as $mapping) {
            $container->addCompilerPass(
                DoctrineOrmMappingsPass::createAttributeMappingDriver(
                    [$mapping['namespace']],
                    [$mapping['dir']],
                    [],
                    false,
                    [$mapping['alias'] => $mapping['namespace']],
                ),
            );
        }
    }

    private function quarantineModuleAtRuntime(string $bundleClass, \Throwable $e): void
    {
        $logFile = $this->getProjectDir().'/cp-core/var/log/module_quarantine.log';
        $dir = \dirname($logFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $line = sprintf(
            '[%s] %s module skipped at runtime because boot() failed. Reason: %s',
            date('Y-m-d H:i:s'),
            $bundleClass,
            $e->getMessage(),
        );

        @file_put_contents($logFile, $line.PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}
