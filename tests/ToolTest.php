<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp\Tests;

use AtelliTech\Hyperf\Mcp\Schema;
use AtelliTech\Hyperf\Mcp\ToolException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * @internal
 */
final class ToolTest extends McpTestCase
{
    public function testToolsAreListedInRegistrationOrder(): void
    {
        $schema = Schema::object(['page' => ['type' => 'integer']], ['page']);
        $server = self::server(['tools' => [self::tool('b', fn () => '', $schema), self::tool('a', fn () => '')]]);

        $this->assertSame([
            ['name' => 'b', 'description' => 'The b tool.', 'inputSchema' => [
                'type' => 'object',
                'properties' => ['page' => ['type' => 'integer']],
                'additionalProperties' => false,
                'required' => ['page'],
            ]],
            ['name' => 'a', 'description' => 'The a tool.', 'inputSchema' => [
                'type' => 'object',
                'properties' => [],
                'additionalProperties' => false,
            ]],
        ], self::json(self::legacy($server, 'tools/list'))['result']['tools']);
        $this->assertEquals(Schema::object(), $server->toolDefinitions()[1]['inputSchema']);
    }

    public function testEmptySchemaPropertiesEncodeAsAnObject(): void
    {
        $response = self::legacy(self::server(['tools' => [self::tool('a', fn () => '')]]), 'tools/list');

        $this->assertStringContainsString('"properties":{}', (string) json_encode($response->body));
    }

    public function testNoToolsListsAnEmptyArray(): void
    {
        $this->assertSame('{"tools":[]}', json_encode(self::legacy(self::server(), 'tools/list')->body['result'] ?? null));
    }

    public function testCallGetsArgumentsAndContext(): void
    {
        $seen = null;
        $tool = self::tool('echo', function (array $arguments, mixed $context) use (&$seen) {
            $seen = [$arguments, $context];

            return 'done';
        });
        $response = self::legacy(self::server(['tools' => [$tool]]), 'tools/call', ['name' => 'echo', 'arguments' => ['x' => 1]], context: 'user-7');

        $this->assertSame([['x' => 1], 'user-7'], $seen);
        $this->assertSame(['content' => [['type' => 'text', 'text' => 'done']], 'isError' => false], self::json($response)['result']);
    }

    public function testMissingArgumentsAreAnEmptyArray(): void
    {
        $seen = null;
        $tool = self::tool('t', function (array $arguments) use (&$seen) {
            $seen = $arguments;

            return '';
        });
        self::legacy(self::server(['tools' => [$tool]]), 'tools/call', ['name' => 't']);

        $this->assertSame([], $seen);
    }

    #[DataProvider('results')]
    public function testNonStringResultsAreJsonEncoded(mixed $result, string $text): void
    {
        $response = self::legacy(self::server(['tools' => [self::tool('t', fn () => $result)]]), 'tools/call', ['name' => 't']);

        $this->assertSame($text, self::json($response)['result']['content'][0]['text']);
        $this->assertArrayNotHasKey('structuredContent', self::json($response)['result']);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function results(): iterable
    {
        yield 'string as is' => ['plain "text"', 'plain "text"'];
        yield 'array as JSON, unicode and slashes unescaped' => [['名' => 'a/b'], '{"名":"a/b"}'];
        yield 'list' => [[1, 2], '[1,2]'];
        yield 'int' => [3, '3'];
        yield 'null' => [null, 'null'];
        yield 'bool' => [false, 'false'];
        yield 'empty array' => [[], '[]'];
    }

    public function testToolExceptionBecomesAnIsErrorResult(): void
    {
        $tool = self::tool('t', fn () => throw new ToolException('page too large'));
        $response = self::legacy(self::server(['tools' => [$tool]]), 'tools/call', ['name' => 't']);

        $this->assertSame(200, $response->status);
        $this->assertSame(['content' => [['type' => 'text', 'text' => 'page too large']], 'isError' => true], self::json($response)['result']);
    }

    public function testOtherExceptionsPropagate(): void
    {
        $tool = self::tool('t', fn () => throw new RuntimeException('db down'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('db down');
        self::legacy(self::server(['tools' => [$tool]]), 'tools/call', ['name' => 't']);
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('invalidCalls')]
    public function testInvalidCallsAreInvalidParams(array $params): void
    {
        $server = self::server(['tools' => [self::tool('t', fn () => $this->fail('must not run'))]]);

        $this->assertRpcError(self::legacy($server, 'tools/call', $params), 200, -32602);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidCalls(): iterable
    {
        yield 'unknown tool' => [['name' => 'nope']];
        yield 'no name' => [[]];
        yield 'name not a string' => [['name' => 1]];
        yield 'arguments a list' => [['name' => 't', 'arguments' => [1]]];
        yield 'arguments a string' => [['name' => 't', 'arguments' => 'x']];
    }

    public function testModernCallIsComplete(): void
    {
        $response = self::modern(self::server(['tools' => [self::tool('t', fn () => 'ok')]]), 'tools/call', ['name' => 't', 'arguments' => ['a' => 1]]);
        $result = self::json($response)['result'];

        $this->assertSame('complete', $result['resultType']);
        $this->assertSame([['type' => 'text', 'text' => 'ok']], $result['content']);
        $this->assertFalse($result['isError']);
    }

    public function testModernToolExceptionIsComplete(): void
    {
        $tool = self::tool('t', fn () => throw new ToolException('no'));
        $result = self::json(self::modern(self::server(['tools' => [$tool]]), 'tools/call', ['name' => 't']))['result'];

        $this->assertTrue($result['isError']);
        $this->assertSame('complete', $result['resultType']);
    }

    public function testModernUnknownToolIs200InvalidParams(): void
    {
        $this->assertRpcError(self::modern(self::server(), 'tools/call', ['name' => 'nope']), 200, -32602);
    }

    public function testDuplicateToolNamesAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate MCP tool name "t"');
        self::server(['tools' => [self::tool('t', fn () => ''), self::tool('t', fn () => '')]]);
    }

    public function testToolsMayBeAnyIterable(): void
    {
        $tools = (function () {
            yield self::tool('t', fn () => '');
        })();

        $this->assertSame('t', self::server(['tools' => $tools])->toolDefinitions()[0]['name']);
    }

    public function testSchemaAllowsAdditionalProperties(): void
    {
        $this->assertTrue(Schema::object(additionalProperties: true)['additionalProperties']);
    }
}
