<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp\Tests;

use AtelliTech\Hyperf\Mcp\PromptArgument;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 2025-11-25 and 2025-06-18: negotiated with `initialize`, the MCP-Protocol-Version header optional.
 * @internal
 */
final class LegacyProtocolTest extends McpTestCase
{
    #[DataProvider('legacyVersions')]
    public function testInitializeAnswersTheRequestedSupportedVersion(string $version): void
    {
        $result = self::json(self::legacy(self::server(), 'initialize', ['protocolVersion' => $version]))['result'];

        $this->assertSame($version, $result['protocolVersion']);
        $this->assertSame(['name' => 'Test', 'version' => '1.2.3'], $result['serverInfo']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function legacyVersions(): iterable
    {
        yield '2025-11-25' => ['2025-11-25'];
        yield '2025-06-18' => ['2025-06-18'];
    }

    #[DataProvider('unsupportedVersions')]
    public function testInitializeFallsBackToTheNewestLegacyVersion(mixed $requested): void
    {
        $params = $requested === null ? [] : ['protocolVersion' => $requested];
        $result = self::json(self::legacy(self::server(), 'initialize', $params))['result'];

        $this->assertSame('2025-11-25', $result['protocolVersion']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unsupportedVersions(): iterable
    {
        yield 'newer' => ['2099-01-01'];
        yield 'older' => ['2024-11-05'];
        yield 'modern' => ['2026-07-28'];
        yield 'not a string' => [20250618];
        yield 'missing' => [null];
    }

    public function testInitializeAdvertisesOnlyToolsWhenNothingElseIsRegistered(): void
    {
        $result = self::json(self::legacy(self::server(), 'initialize', []))['result'];

        $this->assertSame(['tools' => ['listChanged' => false]], $result['capabilities']);
        $this->assertArrayNotHasKey('instructions', $result);
        $this->assertArrayNotHasKey('resultType', $result);
        $this->assertArrayNotHasKey('_meta', $result);
    }

    public function testInitializeAdvertisesPromptsAndResourcesWhenRegistered(): void
    {
        $server = self::server([
            'instructions' => 'Use the tools.',
            'prompts' => [self::prompt('p', [], fn () => 'hi')],
            'resources' => [self::template('app://x/{id}', fn () => null)],
        ]);
        $result = self::json(self::legacy($server, 'initialize', []))['result'];

        $this->assertSame([
            'tools' => ['listChanged' => false],
            'prompts' => ['listChanged' => false],
            'resources' => ['subscribe' => false, 'listChanged' => false],
        ], $result['capabilities']);
        $this->assertSame('Use the tools.', $result['instructions']);
    }

    public function testFixedResourceAloneAdvertisesResources(): void
    {
        $server = self::server(['resources' => [self::resource('app://r', fn () => '')]]);
        $result = self::json(self::legacy($server, 'initialize', []))['result'];

        $this->assertArrayHasKey('resources', $result['capabilities']);
        $this->assertArrayNotHasKey('prompts', $result['capabilities']);
    }

    public function testPingAnswersAnEmptyObject(): void
    {
        $response = self::legacy(self::server(), 'ping');

        $this->assertSame(200, $response->status);
        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', json_encode($response->body));
    }

    public function testUnknownMethodIs200MethodNotFound(): void
    {
        $this->assertRpcError(self::legacy(self::server(), 'nope/nope'), 200, -32601);
    }

    public function testServerDiscoverIsAlwaysModern(): void
    {
        // server/discover makes the request modern, so without _meta it is refused as a modern request.
        $this->assertRpcError(self::legacy(self::server(), 'server/discover'), 400, -32602);
    }

    #[DataProvider('legacyVersions')]
    public function testSupportedVersionHeaderIsAccepted(string $version): void
    {
        $this->assertSame(200, self::legacy(self::server(), 'ping', headers: ['version' => $version])->status);
        $this->assertSame(200, self::legacy(self::server(), 'tools/list', headers: ['version' => $version])->status);
    }

    #[DataProvider('unsupportedHeaders')]
    public function testUnsupportedVersionHeaderIs400(string $version): void
    {
        $response = self::send(self::server(), ['jsonrpc' => '2.0', 'id' => 42, 'method' => 'ping'], ['version' => $version]);

        $this->assertRpcError($response, 400, -32600);
        $this->assertSame(42, self::json($response)['id']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedHeaders(): iterable
    {
        yield 'older' => ['2025-03-26'];
        yield 'unknown' => ['banana'];
    }

    public function testUnsupportedVersionHeaderWithUnreadableIdAnswersIdNull(): void
    {
        $response = self::send(self::server(), ['jsonrpc' => '2.0', 'id' => 1.5, 'method' => 'ping'], ['version' => '2025-03-26']);

        $this->assertRpcError($response, 400, -32600);
        $this->assertNull(self::json($response)['id']);
    }

    public function testUnsupportedVersionHeaderIsCheckedBeforeNotifications(): void
    {
        $response = self::send(self::server(), ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['version' => '2025-03-26']);

        $this->assertSame(400, $response->status);
        $this->assertNull(self::json($response)['id']);
    }

    public function testListResultsCarryNoModernFields(): void
    {
        $server = self::server([
            'tools' => [self::tool('t', fn () => '')],
            'prompts' => [self::prompt('p', [PromptArgument::make('a')], fn () => 'x')],
        ]);

        foreach (['tools/list', 'prompts/list', 'resources/list', 'resources/templates/list'] as $method) {
            $result = self::json(self::legacy($server, $method))['result'];
            $this->assertArrayNotHasKey('resultType', $result, $method);
            $this->assertArrayNotHasKey('ttlMs', $result, $method);
            $this->assertArrayNotHasKey('_meta', $result, $method);
        }
    }

    public function testModernOnlyMethodsAndHeadersDoNotLeakIntoLegacy(): void
    {
        // Mcp-Method / Mcp-Name are only checked on modern requests.
        $response = self::legacy(self::server(), 'ping', headers: ['mcpMethod' => 'tools/list', 'mcpName' => 'x']);

        $this->assertSame(200, $response->status);
    }
}
