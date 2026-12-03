<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp\Tests;

use AtelliTech\Hyperf\Mcp\McpServer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * 2026-07-28: no handshake, `_meta` and mirrored headers on every request.
 * @internal
 */
final class ModernProtocolTest extends McpTestCase
{
    /**
     * Each signal makes the request modern, so an incomplete one is refused with a modern 400.
     *
     * @param array<string, mixed> $extra
     */
    #[DataProvider('modernSignals')]
    public function testRequestIsModernWhenItSaysSo(array $extra, string $header): void
    {
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'] + $extra;

        $this->assertRpcError(self::send(self::server(), $body, ['version' => $header]), 400, -32602);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function modernSignals(): iterable
    {
        yield '_meta protocol version' => [['params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']]], ''];
        yield 'MCP-Protocol-Version header' => [[], '2026-07-28'];
    }

    public function testServerDiscover(): void
    {
        $response = self::modern(self::server(['instructions' => 'Hi.', 'cacheTtlMs' => 5000, 'cacheScope' => 'public']), 'server/discover');
        $result = self::json($response)['result'];

        $this->assertSame(200, $response->status);
        $this->assertSame('complete', $result['resultType']);
        $this->assertSame(['2026-07-28'], $result['supportedVersions']);
        $this->assertSame(['tools' => ['listChanged' => false]], $result['capabilities']);
        $this->assertSame('Hi.', $result['instructions']);
        $this->assertSame(5000, $result['ttlMs']);
        $this->assertSame('public', $result['cacheScope']);
        $this->assertSame(['name' => 'Test', 'version' => '1.2.3'], $result['_meta']['io.modelcontextprotocol/serverInfo']);
    }

    public function testResultTypeComesFirst(): void
    {
        $result = self::json(self::modern(self::server(), 'tools/list'))['result'];

        $this->assertSame('resultType', array_key_first($result));
    }

    public function testCacheHintsDefaultToZeroAndPrivate(): void
    {
        $result = self::json(self::modern(self::server(), 'tools/list'))['result'];

        $this->assertSame(0, $result['ttlMs']);
        $this->assertSame('private', $result['cacheScope']);
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('cacheableMethods')]
    public function testOnlyListsAndReadsCarryCacheHints(string $method, array $params, bool $cacheable): void
    {
        $server = self::server([
            'tools' => [self::tool('t', fn () => 'ok')],
            'prompts' => [self::prompt('p', [], fn () => 'hi')],
            'resources' => [self::resource('app://r', fn () => 'r')],
        ]);
        $result = self::json(self::modern($server, $method, $params))['result'];

        $this->assertSame('complete', $result['resultType']);
        $this->assertArrayHasKey('io.modelcontextprotocol/serverInfo', $result['_meta']);
        $this->assertSame($cacheable, array_key_exists('ttlMs', $result));
        $this->assertSame($cacheable, array_key_exists('cacheScope', $result));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, bool}>
     */
    public static function cacheableMethods(): iterable
    {
        yield 'tools/list' => ['tools/list', [], true];
        yield 'prompts/list' => ['prompts/list', [], true];
        yield 'resources/list' => ['resources/list', [], true];
        yield 'resources/templates/list' => ['resources/templates/list', [], true];
        yield 'resources/read' => ['resources/read', ['uri' => 'app://r'], true];
        yield 'tools/call' => ['tools/call', ['name' => 't'], false];
        yield 'prompts/get' => ['prompts/get', ['name' => 'p'], false];
    }

    #[DataProvider('invalidMeta')]
    public function testMetaMustCarryVersionAndCapabilities(mixed $meta): void
    {
        $params = $meta === null ? [] : ['_meta' => $meta];
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => $params];
        $response = self::send(self::server(), $body, ['version' => self::MODERN, 'mcpMethod' => 'tools/list']);

        $this->assertRpcError($response, 400, -32602);
        $this->assertSame(1, self::json($response)['id']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidMeta(): iterable
    {
        yield 'no _meta' => [null];
        yield '_meta not an object' => ['x'];
        yield 'no client capabilities' => [['io.modelcontextprotocol/protocolVersion' => '2026-07-28']];
        yield 'capabilities a list' => [['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => [1]]];
        yield 'version not a string' => [['io.modelcontextprotocol/protocolVersion' => 20260728, 'io.modelcontextprotocol/clientCapabilities' => new stdClass()]];
    }

    public function testEmptyClientCapabilitiesArrayIsAccepted(): void
    {
        $body = '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":[]}}}';

        $this->assertSame(200, self::send(self::server(), $body, ['version' => self::MODERN, 'mcpMethod' => 'tools/list'])->status);
    }

    public function testClientCapabilitiesWithNumericKeysAreAccepted(): void
    {
        $body = '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{"0":{}}}}}';

        $this->assertSame(200, self::send(self::server(), $body, ['version' => self::MODERN, 'mcpMethod' => 'tools/list'])->status);
    }

    public function testUnsupportedVersionListsTheSupportedOnes(): void
    {
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2099-01-01',
            'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
        ]]];
        $response = self::send(self::server(), $body, ['version' => '2099-01-01', 'mcpMethod' => 'tools/list']);

        $this->assertRpcError($response, 400, -32022);
        $this->assertSame(['supported' => ['2026-07-28'], 'requested' => '2099-01-01'], self::json($response)['error']['data']);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    #[DataProvider('headerMismatches')]
    public function testHeadersMustMirrorTheBody(string $method, array $params, array $headers): void
    {
        $this->assertRpcError(self::modern(self::server(), $method, $params, $headers), 400, -32020);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, string>}>
     */
    public static function headerMismatches(): iterable
    {
        yield 'version header missing' => ['tools/list', [], ['version' => '']];
        yield 'version header differs' => ['tools/list', [], ['version' => '2025-06-18']];
        yield 'Mcp-Method missing' => ['tools/list', [], ['mcpMethod' => '']];
        yield 'Mcp-Method differs' => ['tools/list', [], ['mcpMethod' => 'prompts/list']];
        yield 'Mcp-Name missing on tools/call' => ['tools/call', ['name' => 't'], ['mcpName' => '']];
        yield 'Mcp-Name differs on prompts/get' => ['prompts/get', ['name' => 'p'], ['mcpName' => 'q']];
        yield 'Mcp-Name differs on resources/read' => ['resources/read', ['uri' => 'app://r'], ['mcpName' => 'app://s']];
        yield 'invalid base64 Mcp-Name' => ['tools/call', ['name' => 't'], ['mcpName' => '=?base64?***?=']];
    }

    public function testMcpNameMayBeBase64Encoded(): void
    {
        $tool = self::tool('名前', fn () => 'ok');
        $response = self::modern(self::server(['tools' => [$tool]]), 'tools/call', ['name' => '名前'], ['mcpName' => '=?base64?' . base64_encode('名前') . '?=']);

        $this->assertSame(200, $response->status);
        $this->assertSame('ok', self::json($response)['result']['content'][0]['text']);
    }

    public function testMcpNameIsNotCheckedOnOtherMethods(): void
    {
        $this->assertSame(200, self::modern(self::server(), 'tools/list', headers: ['mcpName' => 'anything'])->status);
    }

    public function testNonStringNameIsLeftToTheHandler(): void
    {
        // Mcp-Name is not compared, and tools/call answers invalid params with 200.
        $this->assertRpcError(self::modern(self::server(), 'tools/call', ['name' => 5], ['mcpName' => '']), 200, -32602);
    }

    #[DataProvider('legacyOnlyMethods')]
    public function testUnknownAndLegacyOnlyMethodsAre404(string $method): void
    {
        $this->assertRpcError(self::modern(self::server(), $method), 404, -32601);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function legacyOnlyMethods(): iterable
    {
        yield 'initialize' => ['initialize'];
        yield 'ping' => ['ping'];
        yield 'unknown' => ['nope/nope'];
    }

    public function testParamsListIs400(): void
    {
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover', 'params' => [1]];

        $this->assertRpcError(self::send(self::server(), $body, ['version' => self::MODERN, 'mcpMethod' => 'server/discover']), 400, -32602);
    }

    public function testNotificationIsAcceptedWithoutMeta(): void
    {
        $response = self::send(self::server(), ['jsonrpc' => '2.0', 'method' => 'notifications/cancelled'], ['version' => self::MODERN]);

        $this->assertSame(202, $response->status);
    }

    public function testVersionListsAreConsistent(): void
    {
        $this->assertSame(['2026-07-28', '2025-11-25', '2025-06-18'], McpServer::PROTOCOL_VERSIONS);
        $this->assertSame(McpServer::PROTOCOL_VERSIONS, [...McpServer::MODERN_VERSIONS, ...McpServer::LEGACY_VERSIONS]);
    }

    public function testNegativeCacheTtlIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::server(['cacheTtlMs' => -1]);
    }

    public function testUnknownCacheScopeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::server(['cacheScope' => 'shared']);
    }
}
