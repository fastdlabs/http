<?php

declare(strict_types=1);

namespace FastD\Http\Request;

use Psr\Http\Client\ClientInterface;
use Swoole\Coroutine;

/**
 * Select a PSR-18 client for the current runtime.
 *
 * FPM and other non-coroutine runtimes keep the existing cURL client. Swoole
 * coroutines receive the non-blocking coroutine client.
 */
class ClientFactory
{
    public static function create(): ClientInterface
    {
        if (class_exists(\Swoole\Coroutine\Http\Client::class) && Coroutine::getCid() > 0) {
            return new SwooleClient();
        }

        return new Client();
    }
}
