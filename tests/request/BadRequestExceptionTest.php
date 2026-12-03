<?php

declare(strict_types=1);

use FastD\Http\Exception\BadRequestException;
use FastD\Http\Request\Request;
use FastD\Http\Request\ServerRequest;
use PHPUnit\Framework\TestCase;

final class BadRequestExceptionTest extends TestCase
{
    private array $server = [];
    private array $post = [];
    private array $get = [];
    private array $cookie = [];
    private array $files = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->post = $_POST;
        $this->get = $_GET;
        $this->cookie = $_COOKIE;
        $this->files = $_FILES;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_POST = $this->post;
        $_GET = $this->get;
        $_COOKIE = $this->cookie;
        $_FILES = $this->files;
    }

    public function testBadRequestExceptionExtendsInvalidArgumentException(): void
    {
        $exception = new BadRequestException('invalid request');

        $this->assertInstanceOf(InvalidArgumentException::class, $exception);
        $this->assertSame('invalid request', $exception->getMessage());
    }

    public function testInvalidMethodInConstructorThrowsBadRequestException(): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Unsupported HTTP method "KTUC" provided');

        new Request('KTUC', 'http://example.com');
    }

    public function testInvalidMethodInWithMethodThrowsBadRequestException(): void
    {
        $request = new Request('GET', 'http://example.com');

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Unsupported HTTP method "TRACE" provided');

        $request->withMethod('TRACE');
    }

    public function testInvalidUriInConstructorThrowsBadRequestException(): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Unsupported scheme "ftp"');

        new Request('GET', 'ftp://example.com');
    }

    public function testMalformedUriInConstructorThrowsBadRequestException(): void
    {
        $this->expectException(BadRequestException::class);

        new Request('GET', 'http://');
    }

    public function testInvalidRequestTargetThrowsBadRequestException(): void
    {
        $request = new Request('GET', 'http://example.com');

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Invalid path provided');

        $request->withRequestTarget('/path?query=1');
    }

    public function testInvalidUriFromGlobalsThrowsBadRequestException(): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'HTTP_HOST' => 'example.com:99999',
            'SERVER_NAME' => 'example.com',
            'SERVER_PORT' => '80',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
        ];
        $_POST = [];
        $_GET = [];
        $_COOKIE = [];
        $_FILES = [];

        $this->expectException(BadRequestException::class);

        ServerRequest::fromGlobals('');
    }
}
