<?php

declare(strict_types=1);

namespace FastD\Http\Tests;

use FastD\Http\Session\FileSessionLock;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

final class FileSessionLockCoroutineTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required.');
        }
    }

    public function testSameInstanceSerializesCoroutinesInOneWorker(): void
    {
        $directory = sys_get_temp_dir() . '/fastd-file-lock-' . bin2hex(random_bytes(4));
        $lock = new FileSessionLock($directory, pollInterval: 0.001);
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

        foreach (glob($directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($directory);

        $this->assertTrue($result['acquired']);
        $this->assertGreaterThan(0.15, $result['elapsed'], 'Second coroutine acquired the same session lock before release.');
    }
}
