<?php

declare(strict_types=1);

namespace App\Core\Module\DependencyInjection\Compiler;

use App\Core\Module\ModuleEventListenerGuard;
use Doctrine\Common\EventSubscriber;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Rewrites every Modules\*-owned doctrine.event_listener/doctrine.event_subscriber
 * tag (#[AsDoctrineListener] included — DoctrineBundle's own attribute pass turns it
 * into the same tag) to run through ModuleEventListenerGuard, exactly as
 * ModuleEventListenerGuardPass already does for Symfony's kernel.* dispatcher.
 *
 * Doctrine's EventManager is a second, independent event system a module can hook
 * into (onFlush, prePersist, postLoad, preUpdate, ...), and most of those events —
 * onFlush and postLoad above all — have no per-entity-class filter at Doctrine's own
 * registration level: they fire on every flush() and every entity load anywhere in
 * the app. A module's listener throwing there used to break the core's own saves and
 * reads, not merely its own module's — the exact "Core Never Dies" violation
 * ModuleEventListenerGuardPass already closed for Symfony's dispatcher, left open
 * here because Doctrine's listener call convention (a method named after the event,
 * not a fixed __invoke()) is a different door.
 *
 * Must run before Symfony\Bridge\Doctrine's RegisterEventListenersAndSubscribersPass
 * (added by DoctrineBundle at TYPE_BEFORE_OPTIMIZATION, default priority 0) actually
 * wires the tagged services into the EventManager — a higher priority at the same
 * stage guarantees this runs first, same ordering principle
 * ModuleEventListenerGuardPass documents against FrameworkBundle's RegisterListenersPass.
 */
final class ModuleDoctrineListenerGuardPass implements CompilerPassInterface
{
    private const MODULE_NAMESPACE_PREFIX = 'Modules\\';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(LoggerInterface::class) && !$container->hasAlias(LoggerInterface::class)) {
            return;
        }

        foreach ($container->findTaggedServiceIds('doctrine.event_listener', true) as $id => $tags) {
            $this->guardListener($container, $id, $tags);
        }

        foreach ($container->findTaggedServiceIds('doctrine.event_subscriber', true) as $id => $_tags) {
            $this->guardSubscriber($container, $id);
        }
    }

    /**
     * @param list<array{event?: string, connection?: string, priority?: int}> $tags
     */
    private function guardListener(ContainerBuilder $container, string $id, array $tags): void
    {
        $definition = $container->getDefinition($id);
        $class = $definition->getClass();

        if ($class === null || !$this->isModuleOwned($class)) {
            return;
        }

        $replacement = [];
        foreach ($tags as $attributes) {
            $eventName = $attributes['event'] ?? null;
            if ($eventName === null) {
                continue;
            }

            $replacement[] = $attributes;
            $this->registerGuard($container, $id, $class, $eventName, $attributes);
        }

        $definition->clearTag('doctrine.event_listener');
    }

    private function guardSubscriber(ContainerBuilder $container, string $id): void
    {
        $definition = $container->getDefinition($id);
        $class = $definition->getClass();

        if ($class === null || !$this->isModuleOwned($class) || !is_a($class, EventSubscriber::class, true)) {
            return;
        }

        // Doctrine's EventSubscriber::getSubscribedEvents() returns a flat list of event
        // names only — no method/priority pairs, Doctrine always calls the method named
        // after the event, same as the listener tag path above.
        foreach ($container->getReflectionClass($class)?->newInstanceWithoutConstructor()?->getSubscribedEvents() ?? [] as $eventName) {
            if (\is_string($eventName)) {
                $this->registerGuard($container, $id, $class, $eventName, []);
            }
        }

        $definition->clearTag('doctrine.event_subscriber');
    }

    /**
     * @param array{connection?: string, priority?: int} $attributes
     */
    private function registerGuard(
        ContainerBuilder $container,
        string $innerServiceId,
        string $innerClass,
        string $eventName,
        array $attributes,
    ): void {
        $guardId = sprintf(
            'cpalius.module_doctrine_listener_guard.%s',
            substr(hash('xxh128', $innerServiceId.'::'.$eventName), 0, 16),
        );

        $guard = new Definition(ModuleEventListenerGuard::class, [
            new Reference($innerServiceId),
            $eventName,
            $eventName,
            $innerClass.'::'.$eventName,
            new Reference(LoggerInterface::class),
            '%kernel.project_dir%',
        ]);
        $guard->addTag('doctrine.event_listener', $attributes + ['event' => $eventName]);
        $guard->setPublic(false);

        $container->setDefinition($guardId, $guard);
    }

    private function isModuleOwned(string $class): bool
    {
        return str_starts_with($class, self::MODULE_NAMESPACE_PREFIX);
    }
}
