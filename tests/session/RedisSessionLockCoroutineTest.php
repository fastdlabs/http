<?php

declare(strict_types=1);

namespace FastD\Http\Tests;

use FastD\Http\Session\RedisSessionLock;
use PHPUnit\Framework\TestCase;
use Redis;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

final class RedisSessionLockCoroutineTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('swoole') || !class_exists(Redis::class)) {
            $this->markTestSkipped('Swoole and Redis extensions are required.');
        }
    }


    public function testLockTtlIsRefreshedWhileHeld(): void
    {
        $refreshes = 0;
        $redis = $this->getMockBuilder(Redis::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['set', 'eval'])
            ->getMock();
        $redis->method('set')->willReturn(true);
        $redis->method('eval')->willReturnCallback(function () use (&$refreshes): int {
            $refreshes++;

            return 1;
        });

        $lock = new RedisSessionLock($redis, prefix: 'audit:', ttlMs: 50, pollInterval: 0.001);

        Coroutine\run(function () use ($lock): void {
            $lock->acquire('session', 1000);
            Coroutine::sleep(0.14);
            $lock->release('session');
        });

        $this->assertGreaterThanOrEqual(1, $refreshes);
    }

    public function testSameInstanceSerializesCoroutinesInOneWorker(): void
    {
        $held = false;
        $redis = $this->getMockBuilder(Redis::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['set', 'eval'])
            ->getMock();

        $redis->method('set')->willReturnCallback(function () use (&$held): bool {
            if ($held) {
                return false;
            }

            $held = true;

            return true;
        });
        $redis->method('eval')->willReturnCallback(function () use (&$held): int {
            $held = false;

            return 1;
        });

        $lock = new RedisSessionLock($redis, prefix: 'audit:', pollInterval: 0.001);
        $firstAcquired = new Channel(1);
        $result = ['acquired' => false, 'elapsed' => 0.0];

        Coroutine\run(function () use ($lock, $firstAcquired, &$result): void {
            Coroutine::create(function () use ($lock, $firstAcquired): void {
                $lock->acquire('session', 1000);
                $firstAcquired->push(true);
                Coroutine::sleep(0.2);
                $lock->release('session');
            });

            $firstAcquired->pop();
            $startedAt = microtime(true);
            $result['acquired'] = $lock->acquire('session', 500);
            $result['elapsed'] = microtime(true) - $startedAt;

            if ($result['acquired']) {
                $lock->release('session');
            }
        });

        $this->assertTrue($result['acquired']);
        $this->assertGreaterThan(0.15, $result['elapsed'], 'Second coroutine acquired the same session lock before release.');
    }
}
