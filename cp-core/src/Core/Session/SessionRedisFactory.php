<?php

declare(strict_types=1);

namespace App\Core\Session;

use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * Connects the session Redis client with at least one second of timeout. A value
 * such as `timeout=0.03` in REDIS_URL made single requests miss Redis and read the
 * file fallback instead, which looked like being logged out at random.
 */
final class SessionRedisFactory
{
    private const MINIMUM_TIMEOUT = 1.0;

    public static function create(string $dsn): object
    {
        return RedisAdapter::createConnection(self::withMinimumTimeout($dsn));
    }

    public static function withMinimumTimeout(string $dsn): string
    {
        return (string) preg_replace_callback(
            '/([?&](?:read_)?timeout=)([^&]*)/',
            static fn (array $m): string => $m[1].max(self::MINIMUM_TIMEOUT, (float) $m[2]),
            $dsn,
        );
    }
}
