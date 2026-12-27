<?php

declare(strict_types=1);

namespace App\Core\Security\Flood;

use App\Core\Settings\SettingsRegistry;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Sliding-window abuse limiter. Identifiers are hashed so e-mail never appears in the row or in
 * a cache key.
 *
 * The attempt window is counted from cp_flood_hits: one row per attempt. It used to be a single
 * array read whole from cache, mutated, and written back whole — two requests arriving together
 * both read the same "before" list and the loser's attempt was silently lost, undercounting every
 * limiter in the app (login, 2FA, the AACP gate, password reset, registration) under a burst of
 * concurrent requests. A bare INSERT has nothing to read first, so there is nothing for a
 * concurrent writer to overwrite; count() then reads the real, committed rows.
 *
 * The hard lock (lock()/unlock()/lockedUntil()) stays on cache: it is a single SET, not a
 * read-modify-write counter, so it was never exposed to that race.
 */
final class FloodService
{
    public const EVENT_LOGIN_IP = 'login_ip';
    public const EVENT_LOGIN_USER = 'login_user';
    public const EVENT_LOCKOUT_COUNT = 'lockout_count';
    public const EVENT_REGISTER = 'register';
    public const EVENT_PASSWORD_RESET = 'password_reset';
    public const EVENT_TWOFACTOR = 'twofactor';
    public const EVENT_TWOFACTOR_EMAIL = 'twofactor_email';
    public const EVENT_AACP_GATE = 'aacp_gate';
    public const EVENT_CSP_REPORT = 'csp_report';

    private const LOCK_PREFIX = 'cp_flood_lock_';

    public function __construct(
        private readonly Connection $connection,
        private readonly CacheItemPoolInterface $cache,
        private readonly SettingsRegistry $settings,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) $this->settings->get('security.flood_enabled', true);
    }

    /**
     * @param bool $failOpen true on login so a cache/database outage cannot lock operators out; false on anonymous abuse paths
     */
    public function isAllowed(string $event, string $identifier, int $limit, int $window, bool $failOpen = false): bool
    {
        try {
            if (!$this->enabled() || $limit <= 0) {
                return true;
            }

            if ($this->lockedUntil($event, $identifier) !== null) {
                return false;
            }

            // Unguarded on purpose: a database failure here must reach this method's own
            // catch below so $failOpen decides the outcome, not count()'s "never throws,
            // answer 0" contract for ordinary callers.
            return $this->countOrThrow($event, $identifier, $window) < $limit;
        } catch (\Throwable) {
            return $failOpen;
        }
    }

    /**
     * Records one attempt and returns how many attempts now sit inside the window.
     * Returns 0 when the attempt could not be recorded.
     */
    public function register(string $event, string $identifier, int $window): int
    {
        if (!$this->enabled()) {
            return 0;
        }

        try {
            $this->connection->insert('cp_flood_hits', [
                'key_hash' => $this->digest($event, $identifier),
                'created_at' => $this->nowSql(),
            ]);

            return $this->countOrThrow($event, $identifier, $window);
        } catch (\Throwable) {
            return 0;
        }
    }

    public function count(string $event, string $identifier, int $window): int
    {
        try {
            return $this->countOrThrow($event, $identifier, $window);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function countOrThrow(string $event, string $identifier, int $window): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM cp_flood_hits WHERE key_hash = :key AND created_at > :cutoff',
            ['key' => $this->digest($event, $identifier), 'cutoff' => $this->cutoffSql($window)],
        );
    }

    /**
     * Drops the attempt window but leaves a hard lock in place. Use unlock() to lift a lockout.
     */
    public function clear(string $event, string $identifier): void
    {
        try {
            $this->connection->delete('cp_flood_hits', ['key_hash' => $this->digest($event, $identifier)]);
        } catch (\Throwable) {
            // Nothing to do: the window expires (ages out of count()) on its own.
        }
    }

    /**
     * Explicitly lifts a hard lock, for an operator unlocking an account by hand.
     */
    public function unlock(string $event, string $identifier): void
    {
        try {
            $this->cache->deleteItem(self::LOCK_PREFIX.$this->digest($event, $identifier));
        } catch (\Throwable) {
            // The lock expires on its own.
        }
    }

    /**
     * Hard block for a fixed duration, independent of the attempt window. Used for
     * account lockout so clearing counters does not silently unlock an account.
     */
    public function lock(string $event, string $identifier, int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        try {
            $item = $this->cache->getItem(self::LOCK_PREFIX.$this->digest($event, $identifier));
            $item->set(time() + $seconds);
            $item->expiresAfter($seconds);
            $this->cache->save($item);
        } catch (\Throwable) {
            // A lock we cannot store degrades to the sliding window above.
        }
    }

    /**
     * @return int|null unix timestamp the lock expires at, or null when not locked
     */
    public function lockedUntil(string $event, string $identifier): ?int
    {
        try {
            $item = $this->cache->getItem(self::LOCK_PREFIX.$this->digest($event, $identifier));
            if (!$item->isHit()) {
                return null;
            }

            $until = (int) $item->get();

            return $until > time() ? $until : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Formatted via an explicit timestamp (never the no-arg DateTime constructor) so the PHPUnit clock mock's time() override still reaches it. */
    private function nowSql(): string
    {
        return date('Y-m-d H:i:s', time());
    }

    private function cutoffSql(int $window): string
    {
        return date('Y-m-d H:i:s', time() - max(1, $window));
    }

    private function digest(string $event, string $identifier): string
    {
        return hash('sha256', $event.'|'.mb_strtolower(trim($identifier)));
    }
}
