<?php

declare(strict_types=1);

namespace App\Core\Performance;

use App\Core\Cache\CacheRebuildManager;

/**
 * Moves the application cache and sessions between files (the default) and Redis,
 * and the fragment cache between files and Memcached. The flags live in .env and
 * are read by config/packages/zz_redis.php while the container is compiled.
 */
final class CacheBackendSwitch
{
    private const KEYS = [
        'redis' => ['CPALIUS_REDIS', 'REDIS_URL'],
        'memcached' => ['CPALIUS_MEMCACHED', 'MEMCACHED_DSN'],
    ];

    public function __construct(
        private readonly EnvFile $env,
        private readonly CacheRebuildManager $rebuild,
    ) {
    }

    public function handles(string $backendId): bool
    {
        return isset(self::KEYS[$backendId]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function enable(string $backendId, array $config): void
    {
        [$flag, $dsnKey] = self::KEYS[$backendId];
        $dsn = $this->dsn($backendId, $config);

        if (($_SERVER[$flag] ?? '') === '1' && ($_SERVER[$dsnKey] ?? '') === $dsn) {
            return;
        }

        // The epoch gives the backend a fresh namespace, so entries left from an earlier period are never read.
        $this->env->set([$flag => '1', $dsnKey => $dsn, 'CPALIUS_CACHE_EPOCH' => (string) time()]);
        $this->rebuild->clearSymfonyCache();
    }

    public function disable(string $backendId): void
    {
        $this->env->set([self::KEYS[$backendId][0] => '0']);
        $this->rebuild->clearSymfonyCache();
    }

    /**
     * @param array<string, mixed> $config
     */
    private function dsn(string $backendId, array $config): string
    {
        $host = trim((string) ($config['host'] ?? '')) ?: '127.0.0.1';
        $port = (int) ($config['port'] ?? 0) ?: ($backendId === 'redis' ? 6379 : 11211);
        $socket = str_starts_with($host, '/');

        if (preg_match($socket ? '#^/[\w.\-/]+$#' : '/^(\[[0-9a-fA-F:]+\]|[0-9a-fA-F:]+|[\w.\-]+)$/', $host) !== 1 || $port < 1 || $port > 65535) {
            throw new \DomainException('aacp.performance.invalid_address');
        }

        if (!$socket && str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '['.$host.']';
        }

        if ($backendId === 'memcached') {
            return 'memcached://'.($socket ? $host : $host.':'.$port);
        }

        $password = (string) ($config['password'] ?? '');
        $auth = $password === '' ? '' : ':'.rawurlencode($password).'@';
        $timeout = max(2.0, (float) ($config['timeout'] ?? 0));

        return 'redis://'.$auth.($socket ? $host : $host.':'.$port).'?timeout='.$timeout;
    }
}
