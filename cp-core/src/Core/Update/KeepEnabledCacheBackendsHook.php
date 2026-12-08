<?php

declare(strict_types=1);

namespace App\Core\Update;

use App\Core\Performance\EnvFile;
use Doctrine\DBAL\Connection;

/**
 * Since 2.6.4 Redis and Memcached are used only when the .env flag is on. A site that
 * had enabled them under AACP -> Performance keeps them; its DSN stays untouched.
 */
final class KeepEnabledCacheBackendsHook implements UpdateHookInterface
{
    private const FLAGS = ['redis' => 'CPALIUS_REDIS', 'memcached' => 'CPALIUS_MEMCACHED'];

    public function __construct(
        private readonly Connection $connection,
        private readonly EnvFile $env,
    ) {
    }

    public function id(): string
    {
        return 'core.2_6_4.keep_enabled_cache_backends';
    }

    public function version(): string
    {
        return '2.6.4';
    }

    public function description(): string
    {
        return 'Keeps Redis / Memcached switched on for sites that enabled them in the performance panel.';
    }

    public function run(): ?string
    {
        $enabled = $this->connection->fetchFirstColumn('SELECT backend_id FROM cp_performance_backend_status WHERE is_enabled = 1');
        $values = [];

        foreach (self::FLAGS as $backendId => $flag) {
            if (\in_array($backendId, $enabled, true)) {
                $values[$flag] = '1';
            }
        }

        if ($values === []) {
            return null;
        }

        // A DomainException here is reported by the update screen and the hook runs again next time.
        $this->env->set($values);

        return 'kept enabled: '.implode(', ', array_keys($values));
    }
}
