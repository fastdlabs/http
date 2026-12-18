<?php

declare(strict_types=1);

namespace FastD\Http\Session\Handler;

use Closure;
use FastD\Http\Session\SessionGcInterface;
use FastD\Http\Session\SessionHandlerInterface;
use Redis;
use RuntimeException;
use Swoole\Coroutine;
use Throwable;

/**
 * Redis session handler with one connection per Swoole coroutine.
 *
 * FPM keeps a single fallback connection. The pool is only used when the
 * caller is inside a coroutine; connections are returned to the idle list when
 * that coroutine ends.
 */
final class RedisSessionHandlerPool implements SessionHandlerInterface, SessionGcInterface
{
    /**
     * @var array<string, RedisSessionHandler>
     */
    private array $fallbackHandlers = [];

    private ?Redis $fallbackConnection = null;

    /**
     * @var list<Redis>
     */
    private array $idle = [];

    private int $connectionCount = 0;

    public function __construct(
        private Closure $connectionFactory,
        private int $ttl = 1440,
        private string $prefix = 'fastd:session:',
        private int $maxDataSize = 8192,
        private int $maxConnections = 20,
    ) {
        if ($this->maxConnections < 1) {
            throw new RuntimeException('Redis session pool size must be at least 1.');
        }
    }

    public function read(string $sessionId): array
    {
        return $this->handler()->read($sessionId);
    }

    public function write(string $sessionId, array $data): bool
    {
        return $this->handler()->write($sessionId, $data);
    }

    public function destroy(string $sessionId): bool
    {
        return $this->handler()->destroy($sessionId);
    }

    public function exists(string $sessionId): bool
    {
        return $this->handler()->exists($sessionId);
    }

    public function gc(int $maxLifetime = 0): int
    {
        return 0;
    }

    private function handler(): RedisSessionHandler
    {
        if (!class_exists(Coroutine::class) || Coroutine::getCid() <= 0) {
            $this->fallbackConnection ??= ($this->connectionFactory)();

            return $this->fallbackHandlers['fallback'] ??= new RedisSessionHandler(
                $this->fallbackConnection,
                $this->ttl,
                $this->prefix,
                $this->maxDataSize,
            );
        }

        $context = Coroutine::getContext();
        $slot = 'fastd.session.redis.' . $this->prefix;

        if (isset($context[$slot])) {
            return $context[$slot];
        }

        $connection = $this->acquire();
        $handler = new RedisSessionHandler($connection, $this->ttl, $this->prefix, $this->maxDataSize);
        $context[$slot] = $handler;

        Coroutine::defer(function () use ($context, $slot, $connection): void {
            if (!isset($context[$slot])) {
                return;
            }

            unset($context[$slot]);
            $this->idle[] = $connection;
        });

        return $handler;
    }

    private function acquire(): Redis
    {
        while ($this->idle !== []) {
            $connection = array_pop($this->idle);

            if ($this->isHealthy($connection)) {
                return $connection;
            }

            $this->closeConnection($connection);
            $this->connectionCount--;
        }

        if ($this->connectionCount >= $this->maxConnections) {
            throw new RuntimeException(sprintf(
                'Redis session pool exhausted; max connections: %d.',
                $this->maxConnections
            ));
        }

        $this->connectionCount++;

        try {
            return ($this->connectionFactory)();
        } catch (Throwable $throwable) {
            $this->connectionCount--;
            throw $throwable;
        }
    }

    private function isHealthy(Redis $connection): bool
    {
        try {
            return (bool) $connection->ping();
        } catch (Throwable) {
            return false;
        }
    }

    private function closeConnection(Redis $connection): void
    {
        try {
            $connection->close();
        } catch (Throwable) {
            // Drop the connection reference; the OS closes it with the process.
        }
    }
}
