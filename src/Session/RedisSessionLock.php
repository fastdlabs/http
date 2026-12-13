<?php

declare(strict_types=1);

namespace FastD\Http\Session;

use Closure;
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

    private const REFRESH_SCRIPT = <<<'LUA'
if redis.call('get', KEYS[1]) == ARGV[1] then
    return redis.call('pexpire', KEYS[1], ARGV[2])
end
return 0
LUA;

    private Redis|Closure $redis;

    public function __construct(
        Redis|Closure $redis,
        private string $prefix = 'fastd:session:lock:',
        private int $ttlMs = 10000,
        private float $pollInterval = 0.01,
    ) {
        $this->redis = $redis;
    }

    public function acquire(string $sessionId, int $timeoutMs = 5000): bool
    {
        $context = $this->coroutineContext();
        $slot = 'fastd.session.redis_lock.' . hash('sha256', $this->prefix . $sessionId);

        if ($context !== null && isset($context[$slot])) {
            return true;
        }

        if ($context === null && isset($this->tokens[$sessionId])) {
            return true;
        }

        $token = bin2hex(random_bytes(16));
        $deadline = microtime(true) + $timeoutMs / 1000;
        $key = $this->prefix . $sessionId;

        do {
            if ($this->connection()->set($key, $token, ['nx', 'px' => $this->ttlMs])) {
                if ($context !== null) {
                    $context[$slot] = $token;
                    $state = new \stdClass();
                    $state->held = true;
                    $state->channel = new \Swoole\Coroutine\Channel(1);
                    $context[$slot . '.state'] = $state;
                    $coroutine = $this->coroutineClass();
                    $coroutine::defer(function () use ($context, $slot, $state): void {
                        $state->held = false;
                        $state->channel->push(true);
                        unset($context[$slot . '.state']);
                    });
                    $coroutine::defer(function () use ($sessionId, $state): void {
                        if ($state->held) {
                            $this->release($sessionId);
                        }
                    });

                    if ($this->ttlMs > 0) {
                        $coroutine::create(function () use ($key, $token, $state): void {
                            $interval = max(0.05, $this->ttlMs / 3000);

                            while ($state->held) {
                                $state->channel->pop((int) ($interval * 1000));

                                if (!$this->isHeld($state)) {
                                    break;
                                }

                                try {
                                    $this->connection()->eval(self::REFRESH_SCRIPT, [$key, $token, $this->ttlMs], 1);
                                } catch (Throwable) {
                                    break;
                                }
                            }
                        });
                    }
                } else {
                    $this->tokens[$sessionId] = $token;
                }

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
        $context = $this->coroutineContext();
        $slot = 'fastd.session.redis_lock.' . hash('sha256', $this->prefix . $sessionId);

        if ($context !== null) {
            if (!isset($context[$slot])) {
                return;
            }

            $token = $context[$slot];
            $state = $context[$slot . '.state'] ?? null;
            if ($state instanceof \stdClass) {
                $state->held = false;
                $state->channel->push(true);
            }
            unset($context[$slot], $context[$slot . '.state']);
        } else {
            if (!isset($this->tokens[$sessionId])) {
                return;
            }

            $token = $this->tokens[$sessionId];
            unset($this->tokens[$sessionId]);
        }

        try {
            $this->connection()->eval(self::RELEASE_SCRIPT, [$this->prefix . $sessionId, $token], 1);
        } catch (Throwable) {
            // Lock TTL is the fallback when the connection is gone.
        }
    }

    private function isHeld(\stdClass $state): bool
    {
        return $state->held;
    }

    private function connection(): Redis
    {
        if ($this->redis instanceof Closure) {
            $this->redis = ($this->redis)();
        }

        return $this->redis;
    }

    private function coroutineClass(): ?string
    {
        return class_exists('Swoole\\Coroutine') ? 'Swoole\\Coroutine' : null;
    }

    private function coroutineContext(): ?object
    {
        $coroutine = $this->coroutineClass();

        if ($coroutine === null || $coroutine::getCid() <= 0) {
            return null;
        }

        return $coroutine::getContext();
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
