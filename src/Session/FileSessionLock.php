<?php

declare(strict_types=1);

namespace FastD\Http\Session;

use RuntimeException;

/**
 * Cross-process session lock backed by flock().
 *
 * The lock survives across FPM workers and Swoole workers because it is
 * enforced by the operating system rather than by in-memory coroutine state.
 */
class FileSessionLock implements SessionLockInterface
{
    /**
     * @var array<string, resource>
     */
    private array $handles = [];

    private string $directory;

    public function __construct(
        string $directory,
        private string $prefix = 'fastd_session_',
        private float $pollInterval = 0.01,
    ) {
        $this->directory = rtrim($directory, DIRECTORY_SEPARATOR);

        if ($this->directory === '') {
            throw new RuntimeException('Session lock directory cannot be empty.');
        }

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Session lock directory "%s" is not available.', $this->directory));
        }
    }

    public function acquire(string $sessionId, int $timeoutMs = 5000): bool
    {
        if (isset($this->handles[$sessionId])) {
            return true;
        }

        $handle = @fopen($this->path($sessionId), 'c');

        if ($handle === false) {
            return false;
        }

        $deadline = microtime(true) + $timeoutMs / 1000;

        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $this->handles[$sessionId] = $handle;

                return true;
            }

            if (microtime(true) >= $deadline) {
                fclose($handle);

                return false;
            }

            $this->pause();
        } while (true);
    }

    public function release(string $sessionId): void
    {
        if (!isset($this->handles[$sessionId])) {
            return;
        }

        $handle = $this->handles[$sessionId];
        flock($handle, LOCK_UN);
        fclose($handle);
        unset($this->handles[$sessionId]);
    }

    private function path(string $sessionId): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $this->prefix . hash('sha256', $sessionId) . '.lock';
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
