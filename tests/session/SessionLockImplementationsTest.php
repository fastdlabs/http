<?php

declare(strict_types=1);

namespace FastD\Http\Tests;

use FastD\Http\Session\FileSessionLock;
use FastD\Http\Session\RedisSessionLock;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Redis;

final class SessionLockImplementationsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/fastd-session-lock-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);
    }

    public function testFileLockSerializesAndReleases(): void
    {
        $first = new FileSessionLock($this->directory, pollInterval: 0.001);
        $second = new FileSessionLock($this->directory, pollInterval: 0.001);

        $this->assertTrue($first->acquire('session'));
        $this->assertFalse($second->acquire('session', 5));

        $first->release('session');

        $this->assertTrue($second->acquire('session', 100));
        $second->release('session');
    }

    public function testFileLockIsReentrantInOneInstance(): void
    {
        $lock = new FileSessionLock($this->directory, pollInterval: 0.001);

        $this->assertTrue($lock->acquire('session'));
        $this->assertTrue($lock->acquire('session'));
        $lock->release('session');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRedisLockUsesTokenAndReleasesWithLua(): void
    {
        if (!class_exists(Redis::class)) {
            $this->markTestSkipped('Redis extension is not available.');
        }

        $redis = $this->getMockBuilder(Redis::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['set', 'eval'])
            ->getMock();

        $redis->expects($this->exactly(2))
            ->method('set')
            ->willReturnOnConsecutiveCalls(false, true);

        $redis->expects($this->once())
            ->method('eval')
            ->with($this->stringContains('redis.call'), $this->isArray(), 1)
            ->willReturn(1);

        $lock = new RedisSessionLock($redis, pollInterval: 0.001);

        $this->assertTrue($lock->acquire('session', 100));
        $lock->release('session');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRedisLockTimesOutWithoutAcquiring(): void
    {
        if (!class_exists(Redis::class)) {
            $this->markTestSkipped('Redis extension is not available.');
        }

        $redis = $this->getMockBuilder(Redis::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['set', 'eval'])
            ->getMock();

        $redis->method('set')->willReturn(false);

        $lock = new RedisSessionLock($redis, pollInterval: 0.001);

        $this->assertFalse($lock->acquire('session', 1));
        $lock->release('session');
    }
}
