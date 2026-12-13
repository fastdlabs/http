<?php

declare(strict_types=1);

namespace FastD\Http\Tests;

use FastD\Http\Session\Handler\RedisSessionHandlerPool;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Redis;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

final class RedisSessionHandlerPoolTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required.');
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSameCoroutineReusesHandlerConnection(): void
    {
        $created = 0;
        $pool = new RedisSessionHandlerPool(function () use (&$created): Redis {
            $created++;
            $redis = $this->createMock(Redis::class);
            $redis->method('get')->willReturn(null);
            $redis->method('ping')->willReturn(true);

            return $redis;
        });

        Coroutine\run(function () use ($pool): void {
            $pool->read('a');
            $pool->read('b');
        });

        $this->assertSame(1, $created);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testConcurrentCoroutinesUseDifferentConnections(): void
    {
        $created = 0;
        $connections = [];
        $pool = new RedisSessionHandlerPool(function () use (&$created, &$connections): Redis {
            $created++;
            $redis = $this->createMock(Redis::class);
            $redis->method('get')->willReturn(null);
            $redis->method('ping')->willReturn(true);
            $connections[] = $redis;

            return $redis;
        });
        $channel = new Channel(1);

        Coroutine\run(function () use ($pool, $channel): void {
            Coroutine::create(function () use ($pool, $channel): void {
                $pool->read('a');
                $channel->push(true);
                Coroutine::sleep(0.02);
            });

            Coroutine::create(function () use ($pool, $channel): void {
                $channel->pop();
                $pool->read('b');
            });
        });

        $this->assertSame(2, $created);
        $this->assertNotSame($connections[0], $connections[1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testPoolExhaustionThrows(): void
    {
        $pool = new RedisSessionHandlerPool(function (): Redis {
            $redis = $this->createMock(Redis::class);
            $redis->method('get')->willReturn(null);
            $redis->method('ping')->willReturn(true);

            return $redis;
        }, maxConnections: 1);
        $started = new Channel(1);
        $error = null;

        Coroutine\run(function () use ($pool, $started, &$error): void {
            Coroutine::create(function () use ($pool, $started): void {
                $pool->read('a');
                $started->push(true);
                Coroutine::sleep(0.02);
            });

            $started->pop();

            try {
                $pool->read('b');
            } catch (RuntimeException $exception) {
                $error = $exception;
            }
        });

        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertStringContainsString('exhausted', $error->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testFallbackUsesOneConnectionOutsideCoroutine(): void
    {
        $created = 0;
        $pool = new RedisSessionHandlerPool(function () use (&$created): Redis {
            $created++;
            $redis = $this->createMock(Redis::class);
            $redis->method('get')->willReturn(null);
            $redis->method('ping')->willReturn(true);

            return $redis;
        });

        $pool->read('a');
        $pool->read('b');

        $this->assertSame(1, $created);
    }
}
