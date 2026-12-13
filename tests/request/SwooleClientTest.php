<?php

declare(strict_types=1);

use FastD\Http\Request\Client;
use FastD\Http\Request\ClientFactory;
use FastD\Http\Request\Request;
use FastD\Http\Request\SwooleClient;
use FastD\Http\Response\Json;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Server as SwooleHttpServer;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;

final class SwooleClientTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required.');
        }
    }

    public function testFactoryUsesCurlClientOutsideCoroutine(): void
    {
        $this->assertInstanceOf(Client::class, ClientFactory::create());
    }

    public function testFactoryUsesCoroutineClientInsideCoroutine(): void
    {
        Coroutine\run(function (): void {
            $this->assertInstanceOf(SwooleClient::class, ClientFactory::create());
        });
    }

    public function testClientRequiresCoroutine(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('inside a Swoole coroutine');

        (new SwooleClient())->sendRequest(new Request('GET', 'http://127.0.0.1/'));
    }

    public function testGetRequestUsesCoroutineClient(): void
    {
        Coroutine\run(function (): void {
            $port = random_int(20000, 40000);
            $server = $this->server($port, function (SwooleRequest $request, SwooleResponse $response): void {
                $response->header('Content-Type', 'application/json');
                $response->end('{"ok":true}');
            });

            $response = (new SwooleClient())->sendRequest(
                new Request('GET', 'http://127.0.0.1:' . $port . '/hello?from=test')
            );

            $server->shutdown();

            $this->assertInstanceOf(Json::class, $response);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertTrue($response['ok']);
        });
    }

    public function testPostBodyIsSent(): void
    {
        Coroutine\run(function (): void {
            $port = random_int(40001, 60000);
            $server = $this->server($port, function (SwooleRequest $request, SwooleResponse $response): void {
                $response->header('Content-Type', 'text/plain');
                $response->end((string)$request->rawContent());
            });

            $request = new Request('POST', 'http://127.0.0.1:' . $port . '/echo');
            $request = $request->withHeader('Content-Type', 'application/json');
            $request = $request->withBody(FastD\Http\Stream\Stream::create('{"name":"FastD"}'));

            $response = (new SwooleClient())->sendRequest($request);

            $server->shutdown();

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('{"name":"FastD"}', (string)$response->getBody());
        });
    }

    private function server(int $port, callable $handler): SwooleHttpServer
    {
        $server = new SwooleHttpServer('127.0.0.1', $port);
        $server->handle('/hello', $handler);
        $server->handle('/echo', $handler);

        Coroutine::create(static function () use ($server): void {
            $server->start();
        });

        Coroutine::sleep(0.02);

        return $server;
    }
}
