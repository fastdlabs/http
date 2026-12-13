<?php

declare(strict_types=1);

namespace FastD\Http\Tests;

require_once __DIR__ . '/ArraySessionHandler.php';

use FastD\Http\Request\ServerRequest;
use FastD\Http\Response\Text;
use FastD\Http\Session\SessionLockInterface;
use FastD\Http\Session\SessionMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final class SessionMiddlewareLockTest extends TestCase
{
    public function testLockWrapsTheWholeSessionLifecycle(): void
    {
        $lock = new RecordingSessionLock();
        $middleware = new SessionMiddleware(new ArraySessionHandler(), lock: $lock);

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Text();
            }
        };

        $middleware->process(new ServerRequest('GET', 'http://example.com/'), $handler);

        $this->assertSame(1, $lock->acquireCalls);
        $this->assertSame(1, $lock->releaseCalls);
    }

    public function testWithLockReturnsACloneAndLeavesTheOriginalUnlocked(): void
    {
        $middleware = new SessionMiddleware(new ArraySessionHandler());
        $lock = new RecordingSessionLock();
        $locked = $middleware->withLock($lock);

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Text();
            }
        };

        $middleware->process(new ServerRequest('GET', 'http://example.com/'), $handler);
        $this->assertSame(0, $lock->acquireCalls);

        $locked->process(new ServerRequest('GET', 'http://example.com/'), $handler);
        $this->assertSame(1, $lock->acquireCalls);
        $this->assertSame(1, $lock->releaseCalls);
    }

    public function testLockFailurePreventsSessionStart(): void
    {
        $lock = new RecordingSessionLock();
        $lock->fail = true;
        $middleware = new SessionMiddleware(new ArraySessionHandler(), lock: $lock);

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Text();
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to acquire lock');

        $middleware->process(new ServerRequest('GET', 'http://example.com/'), $handler);
    }

    public function testLockIsReleasedWhenHandlerThrows(): void
    {
        $lock = new RecordingSessionLock();
        $middleware = new SessionMiddleware(new ArraySessionHandler(), lock: $lock);

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('handler failed');
            }
        };

        try {
            $middleware->process(new ServerRequest('GET', 'http://example.com/'), $handler);
        } catch (RuntimeException $exception) {
            $this->assertSame('handler failed', $exception->getMessage());
        }

        $this->assertSame(1, $lock->releaseCalls);
    }
}

final class RecordingSessionLock implements SessionLockInterface
{
    public int $acquireCalls = 0;

    public int $releaseCalls = 0;

    public bool $fail = false;

    public function acquire(string $sessionId, int $timeoutMs = 5000): bool
    {
        $this->acquireCalls++;

        return !$this->fail;
    }

    public function release(string $sessionId): void
    {
        $this->releaseCalls++;
    }
}
