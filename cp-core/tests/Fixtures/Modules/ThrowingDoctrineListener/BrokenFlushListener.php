<?php

declare(strict_types=1);

namespace Modules\ThrowingDoctrineListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Exactly how ClientBilling\Service\KbSaveListener and
 * Marketplace\Seo\MarketplaceIndexNow wire themselves: #[AsDoctrineListener]
 * on a Doctrine ORM event. Always throws, so ModuleIsolationTest can prove
 * ModuleDoctrineListenerGuardPass catches it — Doctrine's EventManager calls
 * the method named after the event (onFlush here), not a fixed __invoke().
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class BrokenFlushListener
{
    public const FAILURE_MESSAGE = 'BrokenFlushListener kasitli olarak onFlush sirasinda patladi.';

    public function onFlush(OnFlushEventArgs $args): void
    {
        throw new \RuntimeException(self::FAILURE_MESSAGE);
    }
}
