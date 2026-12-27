<?php

declare(strict_types=1);

namespace App\Core\Version;

use App\Core\Account\AdminAlertNotifier;
use App\Core\Extension\ExtensionCatalogue;
use App\Core\Notification\Repository\NotificationRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Puts every available update (core, modules, themes) into the administrators' notification bell.
 *
 * One notification per item and version: the dedupe key stops the daily check from repeating itself,
 * and a newer version of the same item raises a fresh one.
 */
final class UpdateNotifier
{
    public const EVENT = 'system.update.available';

    public function __construct(
        private readonly ReleaseChecker $releases,
        private readonly ExtensionCatalogue $catalogue,
        private readonly AdminAlertNotifier $alerts,
        private readonly UrlGeneratorInterface $urls,
        private readonly NotificationRepository $notifications,
    ) {
    }

    /**
     * @return int how many items were announced to the administrators
     */
    public function announce(): int
    {
        $this->forgetInstalled();

        $sent = 0;
        $status = $this->releases->status();

        if ($status !== null && $status['outdated']) {
            $this->send('core', 'CPalius CMF', $status['version'], 'aacp_sysupdate_index');
            ++$sent;
        }

        foreach (['modules', 'themes', 'addons'] as $type) {
            foreach ($this->catalogue->entries($type) as $entry) {
                if ($entry['status'] !== 'update' || !$entry['compatible']) {
                    continue;
                }

                $this->send($type.':'.$entry['name'], $entry['title'], $entry['latest'], $type === 'addons' ? 'aacp_store' : 'aacp_extension_updates');
                ++$sent;
            }
        }

        return $sent;
    }

    /** Removes "update available" notices for versions that are installed by now. */
    private function forgetInstalled(): void
    {
        $installed = ['core' => CpVersion::VERSION];
        foreach (['modules', 'themes', 'addons'] as $type) {
            foreach ($this->catalogue->entries($type) as $entry) {
                if ($entry['installed'] !== null) {
                    $installed[$type.':'.$entry['name']] = $entry['installed'];
                }
            }
        }

        $obsolete = array_values(array_filter(
            $this->notifications->dedupeKeys(self::EVENT),
            static fn (string $key): bool => self::isInstalled($key, $installed),
        ));
        $this->notifications->deleteByDedupeKeys(self::EVENT, $obsolete);
    }

    /**
     * @param string                $dedupeKey "update:<item>:<version>"
     * @param array<string, string> $installed item => installed version
     */
    public static function isInstalled(string $dedupeKey, array $installed): bool
    {
        $at = strrpos($dedupeKey, ':');
        if ($at === false || !str_starts_with($dedupeKey, 'update:')) {
            return false;
        }
        $have = $installed[substr($dedupeKey, 7, $at - 7)] ?? null;

        return $have !== null && version_compare(substr($dedupeKey, $at + 1), $have, '<=');
    }

    private function send(string $key, string $title, string $version, string $route): void
    {
        $this->alerts->notifyAdmins(self::EVENT, [
            'name' => $title,
            'version' => $version,
            'url' => $this->urls->generate($route),
        ], null, 'update:'.$key.':'.$version);
    }
}
