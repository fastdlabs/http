<?php

declare(strict_types=1);

namespace FastD\Http\Session;

use Redis;
use Throwable;

/**
 * Cross-worker session lock backed by Redis SET NX with a token release.
 *
 * Use a dedicated Redis connection for locks when possible: sharing the
 * connection used by session storage still works, but separates latency and
 * failure domains when the deployment supports it.
 */
class RedisSessionLock implements SessionLockInterface
{
    /**
     * @var array<string, string> session id => lock token
     */
    private array $tokens = [];

    private const RELEASE_SCRIPT = <<<'LUA'
if redis.call('get', KEYS[1]) == ARGV[1] then
    return redis.call('del', KEYS[1])
end
return 0
LUA;

    public function __construct(
        private Redis $redis,
        private string $prefix = 'fastd:session:lock:',
        private int $ttlMs = 10000,
        private float $pollInterval = 0.01,
    ) {
    }

    public function acquire(string $sessionId, int $timeoutMs = 5000): bool
    {
        if (isset($this->tokens[$sessionId])) {
            return true;
        }

        $token = bin2hex(random_bytes(16));
        $deadline = microtime(true) + $timeoutMs / 1000;
        $key = $this->prefix . $sessionId;

        do {
            if ($this->redis->set($key, $token, ['nx', 'px' => $this->ttlMs])) {
                $this->tokens[$sessionId] = $token;

                return true;
            }

            if (microtime(true) >= $deadline) {
                return false;
            }

            $this->pause();
        } while (true);
    }

    public function release(string $sessionId): void
    {
        if (!isset($this->tokens[$sessionId])) {
            return;
        }

        $token = $this->tokens[$sessionId];
        unset($this->tokens[$sessionId]);

        try {
            $this->redis->eval(self::RELEASE_SCRIPT, [$this->prefix . $sessionId, $token], 1);
        } catch (Throwable) {
            // Lock TTL is the fallback when the connection is gone.
        }
    }

    private function pause(): void
    {
        $coroutine = class_exists('Swoole\\Coroutine') ? 'Swoole\\Coroutine' : null;

        if ($coroutine !== null && $coroutine::getCid() > 0) {
            $coroutine::sleep($this->pollInterval);

            return;
        }

        usleep((int)($this->pollInterval * 1000000));
    }
}
