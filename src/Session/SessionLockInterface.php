<?php

declare(strict_types=1);

namespace FastD\Http\Session;

/**
 * Serializes concurrent work for one session id.
 *
 * Implementations should be scoped to the runtime that needs them. The
 * middleware leaves locking disabled when no implementation is supplied.
 */
interface SessionLockInterface
{
    /**
     * Acquire the lock for one session.
     *
     * @return bool false when the timeout expires
     */
    public function acquire(string $sessionId, int $timeoutMs = 5000): bool;

    /**
     * Release the lock held by the current execution context.
     */
    public function release(string $sessionId): void;
}
