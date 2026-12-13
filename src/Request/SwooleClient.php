<?php

declare(strict_types=1);

namespace FastD\Http\Request;

use FastD\Http\Exception\NetworkException;
use FastD\Http\Response\Json;
use FastD\Http\Response\Text;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client as SwooleHttpClient;
use Throwable;

/**
 * PSR-18 client backed by Swoole's coroutine HTTP client.
 *
 * The synchronous PSR-18 contract remains unchanged; the Swoole client makes
 * the network operation yield to other coroutines in the current worker.
 */
class SwooleClient implements ClientInterface
{
    public function __construct(
        private float $timeout = 30.0,
        private float $connectTimeout = 10.0,
        private bool $sslVerifyPeer = false,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if (!class_exists(SwooleHttpClient::class) || Coroutine::getCid() <= 0) {
            throw new RuntimeException('SwooleClient must be used inside a Swoole coroutine.');
        }

        $uri = $request->getUri();
        $scheme = strtolower($uri->getScheme());
        $host = $uri->getHost();
        $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);
        $ssl = $scheme === 'https';
        $client = new SwooleHttpClient($host, $port, $ssl);

        $client->set([
            'timeout' => $this->timeout,
            'connect_timeout' => $this->connectTimeout,
            'ssl_verify_peer' => $this->sslVerifyPeer,
        ]);

        $headers = [];

        foreach ($request->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }

        $hasHost = false;

        foreach (array_keys($headers) as $name) {
            if (strcasecmp((string)$name, 'host') === 0) {
                $hasHost = true;
                break;
            }
        }

        if (!$hasHost) {
            $headers['Host'] = $host . ($port === ($ssl ? 443 : 80) ? '' : ':' . $port);
        }

        $client->setHeaders($headers);
        $client->setMethod($request->getMethod());

        $body = (string)$request->getBody();

        if ($body !== '') {
            $client->setData($body);
        }

        $path = $uri->getPath() === '' ? '/' : $uri->getPath();
        $query = $uri->getQuery();

        if ($query !== '') {
            $path .= '?' . $query;
        }

        try {
            if (!$client->execute($path)) {
                throw new NetworkException(
                    sprintf('Swoole HTTP request failed: %s', $client->errCode),
                    $client->errCode,
                    null,
                    $request,
                );
            }

            $headers = $client->headers ?? [];
            $contentType = '';

            foreach ($headers as $name => $value) {
                if (strcasecmp((string)$name, 'content-type') === 0) {
                    $contentType = is_array($value) ? (string)($value[0] ?? '') : (string)$value;
                    break;
                }
            }

            $body = (string)($client->body ?? '');
            $status = (int)$client->statusCode;

            if (str_contains(strtolower($contentType), 'application/json')) {
                $decoded = json_decode($body, true);

                return new Json($status, is_array($decoded) ? $decoded : [], $headers);
            }

            return new Text($status, $body, $headers);
        } catch (Throwable $throwable) {
            if ($throwable instanceof NetworkException) {
                throw $throwable;
            }

            throw new NetworkException($throwable->getMessage(), (int)$throwable->getCode(), $throwable, $request);
        } finally {
            $client->close();
        }
    }
}
