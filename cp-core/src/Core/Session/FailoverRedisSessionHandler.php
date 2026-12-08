<?php

declare(strict_types=1);

namespace App\Core\Session;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Wraps RedisSessionHandler: when Redis fails twice in a row, the rest of the request uses file sessions
 * (var/sessions) and the failure is logged. The site stays up; the visitor may appear signed out meanwhile.
 */
final class FailoverRedisSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface, ResetInterface
{
    private readonly NativeFileSessionHandler $fallback;

    /** Once true, read and write stay on the same storage for the rest of the request. */
    private bool $failed = false;

    public function __construct(
        private readonly RedisSessionHandler $primary,
        string $fallbackSavePath,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->fallback = new NativeFileSessionHandler($fallbackSavePath);
    }

    public function open(string $path, string $name): bool
    {
        // Open both handlers up front; Redis errors surface on read/write, not on open().
        $this->primary->open($path, $name);
        $this->fallback->open($path, $name);

        return true;
    }

    public function close(): bool
    {
        // Symmetric to open(): close both handlers; ignore primary close errors when fallback is active.
        try {
            $this->primary->close();
        } catch (\Throwable) {
        }

        return $this->fallback->close();
    }

    public function read(string $id): string|false
    {
        return $this->run(fn (): string|false => $this->primary->read($id), fn (): string|false => $this->fallback->read($id));
    }

    public function write(string $id, string $data): bool
    {
        return $this->run(fn (): bool => $this->primary->write($id, $data), fn (): bool => $this->fallback->write($id, $data));
    }

    public function destroy(string $id): bool
    {
        return $this->run(fn (): bool => $this->primary->destroy($id), fn (): bool => $this->fallback->destroy($id));
    }

    public function gc(int $max_lifetime): int|false
    {
        return $this->run(fn (): int|false => $this->primary->gc($max_lifetime), fn (): int|false => $this->fallback->gc($max_lifetime));
    }

    public function validateId(string $id): bool
    {
        // Native fallback has no validateId(); simulate it via non-empty read() result.
        return $this->run(fn (): bool => $this->primary->validateId($id), fn (): bool => '' !== $this->fallback->read($id));
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        // Fallback has no updateTimestamp(); native equivalent is write().
        return $this->run(fn (): bool => $this->primary->updateTimestamp($id, $data), fn (): bool => $this->fallback->write($id, $data));
    }

    public function reset(): void
    {
        $this->failed = false;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $primaryCall
     * @param \Closure(): T $fallbackCall
     *
     * @return T
     */
    private function run(\Closure $primaryCall, \Closure $fallbackCall): mixed
    {
        if (!$this->failed) {
            try {
                return $primaryCall();
            } catch (\Throwable) {
            }

            try {
                return $primaryCall();
            } catch (\Throwable $e) {
                $this->failed = true;
                // "error", not "warning": the production log only keeps requests that reach error level.
                $this->logger?->error('Session Redis did not answer; using file sessions for this request: {message}', ['message' => $e->getMessage()]);
            }
        }

        return $fallbackCall();
    }
}
