<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp\Tests;

use AtelliTech\Hyperf\Mcp\McpServer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * HTTP-level checks made before any JSON-RPC method runs.
 * @internal
 */
final class TransportTest extends McpTestCase
{
    #[DataProvider('nonPostMethods')]
    public function testOnlyPostIsServed(string $method): void
    {
        $response = self::send(self::server(), '', ['method' => $method]);

        $this->assertSame(405, $response->status);
        $this->assertNull($response->body);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonPostMethods(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'DELETE' => ['DELETE'];
        yield 'PUT' => ['PUT'];
    }

    public function testMethodIsCaseInsensitive(): void
    {
        $response = self::legacy(self::server(), 'ping', headers: ['method' => 'post']);

        $this->assertSame(200, $response->status);
    }

    #[DataProvider('origins')]
    public function testOriginMustMatchHost(string $origin, string $host, int $status): void
    {
        $response = self::legacy(self::server(), 'ping', headers: ['origin' => $origin, 'host' => $host]);

        $this->assertSame($status, $response->status);
        if ($status === 403) {
            $this->assertRpcError($response, 403, -32600);
            $this->assertNull(self::json($response)['id']);
        }
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function origins(): iterable
    {
        yield 'no Origin' => ['', 'example.com', 200];
        yield 'same host' => ['https://example.com', 'example.com', 200];
        yield 'ports are ignored' => ['http://localhost:6274', 'localhost:9501', 200];
        yield 'case-insensitive' => ['https://EXAMPLE.com', 'example.COM', 200];
        yield 'other host' => ['https://evil.test', 'example.com', 403];
        yield 'subdomain' => ['https://a.example.com', 'example.com', 403];
        yield 'no Host' => ['https://example.com', '', 403];
        yield 'Origin without a host' => ['null', 'example.com', 403];
    }

    #[DataProvider('allowListOrigins')]
    public function testAllowedOriginsMustMatchExactly(string $origin, int $status): void
    {
        $server = self::server(['allowedOrigins' => ['http://localhost:9501', 'HTTPS://App.Example.com/']]);
        $response = self::legacy($server, 'ping', headers: ['origin' => $origin, 'host' => 'localhost:9501']);

        $this->assertSame($status, $response->status);
        if ($status === 403) {
            $this->assertRpcError($response, 403, -32600);
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function allowListOrigins(): iterable
    {
        yield 'no Origin' => ['', 200];
        yield 'exact match' => ['http://localhost:9501', 200];
        yield 'listed with other case and a trailing slash' => ['https://app.example.com', 200];
        yield 'other port' => ['http://localhost:3000', 403];
        yield 'no port' => ['http://localhost', 403];
        yield 'other scheme' => ['https://localhost:9501', 403];
        yield 'other host' => ['http://evil.test:9501', 403];
        yield 'Origin without a host' => ['null', 403];
    }

    public function testAllowedOriginsIgnoreTheHostHeader(): void
    {
        // DNS rebinding: the attacker's page sets both Origin and Host to its own name.
        $server = self::server(['allowedOrigins' => ['http://localhost:9501']]);
        $response = self::legacy($server, 'ping', headers: ['origin' => 'http://evil.test:9501', 'host' => 'evil.test:9501']);

        $this->assertRpcError($response, 403, -32600);
    }

    public function testAllowedOriginsDropTheDefaultPort(): void
    {
        $server = self::server(['allowedOrigins' => ['https://app.example.com:443', 'http://localhost:80']]);

        $this->assertSame(200, self::legacy($server, 'ping', headers: ['origin' => 'https://app.example.com'])->status);
        $this->assertSame(200, self::legacy($server, 'ping', headers: ['origin' => 'http://localhost'])->status);
    }

    #[DataProvider('invalidAllowedOrigins')]
    public function testInvalidAllowedOriginIsRefused(mixed $origin): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::server(['allowedOrigins' => [$origin]]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidAllowedOrigins(): iterable
    {
        yield 'wildcard' => ['*'];
        yield 'empty' => [''];
        yield 'no scheme' => ['app.example.com'];
        yield 'path' => ['https://app.example.com/mcp'];
        yield 'query' => ['https://app.example.com?a=1'];
        yield 'user' => ['https://me@app.example.com'];
        yield 'comma-separated' => ['https://a.test,https://b.test'];
        yield 'not a string' => [['https://app.example.com']];
    }

    public function testEmptyAllowedOriginsAcceptOnlyRequestsWithoutOrigin(): void
    {
        $server = self::server(['allowedOrigins' => []]);

        $this->assertSame(200, self::legacy($server, 'ping', headers: ['origin' => ''])->status);
        $this->assertSame(403, self::legacy($server, 'ping', headers: ['origin' => 'http://localhost:9501', 'host' => 'localhost:9501'])->status);
    }

    public function testOriginIsCheckedBeforeTheMethod(): void
    {
        $response = self::send(self::server(), '', ['method' => 'GET', 'origin' => 'https://evil.test']);

        $this->assertSame(403, $response->status);
    }

    #[DataProvider('acceptHeaders')]
    public function testAcceptMustListJsonAndEventStream(string $accept, int $status): void
    {
        $response = self::legacy(self::server(), 'ping', headers: ['accept' => $accept]);

        $this->assertSame($status, $response->status);
        if ($status === 406) {
            $this->assertRpcError($response, 406, -32600);
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function acceptHeaders(): iterable
    {
        yield 'both' => ['application/json, text/event-stream', 200];
        yield 'reversed, with parameters and spaces' => ['text/event-stream;q=0.9 ,  APPLICATION/JSON', 200];
        yield 'JSON only' => ['application/json', 406];
        yield 'SSE only' => ['text/event-stream', 406];
        yield 'wildcard' => ['*/*', 406];
        yield 'missing' => ['', 406];
    }

    public function testBodyOverTheLimitIsAParseError(): void
    {
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        $server = self::server(['maxBodySize' => strlen($body) - 1]);

        $this->assertRpcError(self::send($server, $body), 400, -32700);
        $this->assertSame(200, self::send(self::server(['maxBodySize' => strlen($body)]), $body)->status);
    }

    #[DataProvider('malformedBodies')]
    public function testMalformedBodiesAre400(string $body, int $code): void
    {
        $response = self::send(self::server(), $body);

        $this->assertRpcError($response, 400, $code);
        $this->assertNull(self::json($response)['id']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function malformedBodies(): iterable
    {
        yield 'not JSON' => ['{', -32700];
        yield 'empty' => ['', -32700];
        yield 'nested deeper than 32' => [str_repeat('[', 40) . str_repeat(']', 40), -32700];
        yield 'a string' => ['"ping"', -32600];
        yield 'a batch' => ['[{"jsonrpc":"2.0","id":1,"method":"ping"}]', -32600];
        yield 'an empty array' => ['[]', -32600];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidEnvelopes')]
    public function testInvalidEnvelopesAreInvalidRequestWith200(array $body, int|string|null $id): void
    {
        $response = self::send(self::server(), $body);

        $this->assertRpcError($response, 200, -32600);
        $this->assertSame($id, self::json($response)['id']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, null|int|string}>
     */
    public static function invalidEnvelopes(): iterable
    {
        yield 'no jsonrpc' => [['id' => 7, 'method' => 'ping'], 7];
        yield 'jsonrpc 1.0' => [['jsonrpc' => '1.0', 'id' => 'a', 'method' => 'ping'], 'a'];
        yield 'no method' => [['jsonrpc' => '2.0', 'id' => 7], 7];
        yield 'empty method' => [['jsonrpc' => '2.0', 'id' => 7, 'method' => ''], 7];
        yield 'method not a string' => [['jsonrpc' => '2.0', 'id' => 7, 'method' => 1], 7];
        yield 'id not echoed when invalid' => [['jsonrpc' => '2.0', 'id' => 1.5], null];
    }

    #[DataProvider('invalidIds')]
    public function testIdMustBeStringOrInteger(mixed $id): void
    {
        $response = self::send(self::server(), ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'ping']);

        $this->assertRpcError($response, 200, -32600);
        $this->assertNull(self::json($response)['id']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidIds(): iterable
    {
        yield 'null' => [null];
        yield 'float' => [1.5];
        yield 'object' => [['a' => 1]];
        yield 'bool' => [true];
    }

    public function testStringIdIsEchoed(): void
    {
        $response = self::send(self::server(), ['jsonrpc' => '2.0', 'id' => 'abc', 'method' => 'ping']);

        $this->assertSame('abc', self::json($response)['id']);
    }

    public function testNotificationGets202WithNoBody(): void
    {
        $response = self::send(self::server(), ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $this->assertSame(202, $response->status);
        $this->assertNull($response->body);
    }

    public function testNotificationOfAnyMethodIsAccepted(): void
    {
        $tool = self::tool('boom', fn () => $this->fail('a notification must not run a tool'));
        $response = self::send(self::server(['tools' => [$tool]]), ['jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => ['name' => 'boom']]);

        $this->assertSame(202, $response->status);
    }

    #[DataProvider('invalidParams')]
    public function testParamsMustBeAnObject(mixed $params): void
    {
        $response = self::send(self::server(), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => $params]);

        $this->assertRpcError($response, 200, -32602);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidParams(): iterable
    {
        yield 'a list' => [[1, 2]];
        yield 'a string' => ['x'];
        yield 'a number' => [3];
    }

    public function testParamsObjectWithNumericKeysIsAccepted(): void
    {
        $response = self::send(self::server(), '{"jsonrpc":"2.0","id":1,"method":"ping","params":{"0":"x"}}');

        $this->assertSame(200, $response->status);
        $this->assertArrayHasKey('result', self::json($response));
    }

    public function testEmptyParamsArrayIsAccepted(): void
    {
        $response = self::send(self::server(), '{"jsonrpc":"2.0","id":1,"method":"ping","params":[]}');

        $this->assertSame(200, $response->status);
    }

    public function testDefaultBodyLimitIs20MiB(): void
    {
        $this->assertSame(20 * 1024 * 1024, McpServer::DEFAULT_MAX_BODY_SIZE);
    }
}
