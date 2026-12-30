<?php

declare(strict_types=1);

namespace App\Core\Time;

use App\Core\Settings\SettingsRegistry;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Makes core.timezone the PHP default for web and CLI alike. Datetime columns carry no zone, so a cron
 * process and a web request running under different php.ini zones would disagree about every timestamp.
 */
final class SiteTimezoneSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly SettingsRegistry $settings)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['apply', 4096],
            ConsoleEvents::COMMAND => ['apply', 4096],
        ];
    }

    public function apply(): void
    {
        try {
            self::use((string) $this->settings->get('core.timezone', 'Europe/Istanbul'));
        } catch (\Throwable) {
            // No database yet (installer, cache:clear): the server's zone stays.
        }
    }

    public static function use(string $zone): void
    {
        if (\in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
            date_default_timezone_set($zone);
        }
    }
}
