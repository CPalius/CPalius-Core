<?php

declare(strict_types=1);

namespace Modules\ThrowingDoctrineListener;

use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * User-space module fixture whose Doctrine onFlush listener always throws —
 * proof that a module hooking Doctrine's EventManager (exactly the real
 * pattern ClientBilling\Service\KbSaveListener and
 * Marketplace\Seo\MarketplaceIndexNow use) needs the same isolation
 * ModuleEventListenerGuardPass already gives Symfony's own kernel.* events.
 * onFlush has no per-entity filter at Doctrine's registration level: it
 * fires on every flush() anywhere in the app, so an unguarded throw here
 * breaks saving a core entity that has nothing to do with this module.
 */
final class ThrowingDoctrineListenerModule extends Bundle
{
}
