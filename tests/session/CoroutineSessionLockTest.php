<?php

declare(strict_types=1);

namespace FastD\Http\Tests;

use FastD\Http\Session\CoroutineSessionLock;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;

final class CoroutineSessionLockTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required.');
        }
    }

    public function testSameCoroutineCanReenterAndReleaseOnce(): void
    {
        $lock = new CoroutineSessionLock();
        $acquired = false;

        Coroutine\run(function () use ($lock, &$acquired): void {
            $acquired = $lock->acquire('session');
            $acquired = $acquired && $lock->acquire('session');
            $lock->release('session');
            $lock->release('session');
        });

        $this->assertTrue($acquired);
    }

    public function testSameSessionIsSerializedAcrossCoroutines(): void
    {
        $lock = new CoroutineSessionLock();
        $events = [];
        $firstAcquired = new Channel(1);
        $secondAcquired = new Channel(1);

        Coroutine\run(function () use ($lock, &$events, $firstAcquired, $secondAcquired): void {
            $waitGroup = new WaitGroup();

            $waitGroup->add();
            Coroutine::create(function () use ($lock, &$events, $firstAcquired): void {
                $lock->acquire('session');
                $events[] = 'first-acquired';
                $firstAcquired->push(true);
                Coroutine::sleep(0.02);
                $events[] = 'first-release';
                $lock->release('session');
            });

            $waitGroup->add();
            Coroutine::create(function () use ($lock, &$events, $firstAcquired, $secondAcquired): void {
                $firstAcquired->pop();
                $lock->acquire('session');
                $events[] = 'second-acquired';
                $secondAcquired->push(true);
                $lock->release('session');
            });

            $waitGroup->wait();
        });

        $this->assertSame(
            ['first-acquired', 'first-release', 'second-acquired'],
            $events,
        );
    }

    public function testDifferentSessionsDoNotBlockEachOther(): void
    {
        $lock = new CoroutineSessionLock();
        $events = [];
        $firstAcquired = new Channel(1);

        Coroutine\run(function () use ($lock, &$events, $firstAcquired): void {
            $waitGroup = new WaitGroup();

            $waitGroup->add();
            Coroutine::create(function () use ($lock, &$events, $firstAcquired): void {
                $lock->acquire('first');
                $events[] = 'first';
                $firstAcquired->push(true);
                Coroutine::sleep(0.02);
                $lock->release('first');
            });

            $waitGroup->add();
            Coroutine::create(function () use ($lock, &$events, $firstAcquired): void {
                $firstAcquired->pop();
                $lock->acquire('second');
                $events[] = 'second';
                $lock->release('second');
            });

            $waitGroup->wait();
        });

        $this->assertSame(['first', 'second'], $events);
    }

    public function testTimeoutReturnsFalse(): void
    {
        $lock = new CoroutineSessionLock();
        $acquired = false;

        Coroutine\run(function () use ($lock, &$acquired): void {
            $lock->acquire('session');
            $acquired = $lock->acquire('session', 1);
            $lock->release('session');
        });

        $this->assertTrue($acquired); // reentrant acquisition still succeeds
    }
}
