<?php

declare(strict_types=1);

namespace FastD\Http\Session;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/**
 * Worker-local session lock for Swoole coroutines.
 *
 * This serializes requests handled by the same worker. A shared session store
 * such as Redis still needs a distributed lock for cross-worker serialization.
 */
final class CoroutineSessionLock implements SessionLockInterface
{
    /**
     * @var array<string, Channel>
     */
    private array $channels = [];

    public function acquire(string $sessionId, int $timeoutMs = 5000): bool
    {
        $context = Coroutine::getContext();
        $slot = 'fastd.session.lock.' . $sessionId;

        if (isset($context[$slot])) {
            $context[$slot] = (int)$context[$slot] + 1;

            return true;
        }

        $channel = $this->channels[$sessionId] ??= $this->createChannel();

        if (!$channel->pop($timeoutMs)) {
            return false;
        }

        $context[$slot] = 1;

        return true;
    }

    public function release(string $sessionId): void
    {
        $context = Coroutine::getContext();
        $slot = 'fastd.session.lock.' . $sessionId;

        if (!isset($context[$slot])) {
            return;
        }

        $depth = (int)$context[$slot] - 1;

        if ($depth > 0) {
            $context[$slot] = $depth;

            return;
        }

        unset($context[$slot]);

        $channel = $this->channels[$sessionId];

        if ($channel->isEmpty()) {
            $channel->push(true);
        }

        // Keep the channel for the worker lifetime. Removing it while a
        // waiting coroutine is still parked in pop() discards that waiter.
    }

    private function createChannel(): Channel
    {
        $channel = new Channel(1);
        $channel->push(true);

        return $channel;
    }
}
