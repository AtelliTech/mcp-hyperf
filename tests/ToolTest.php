<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp\Tests;

use AtelliTech\Hyperf\Mcp\McpTool;
use AtelliTech\Hyperf\Mcp\McpToolAnnotations;
use AtelliTech\Hyperf\Mcp\Schema;
use AtelliTech\Hyperf\Mcp\ToolException;
use AtelliTech\Hyperf\Mcp\ToolResult;
use Closure;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;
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

    public function testArgumentsWithNumericKeysAreAccepted(): void
    {
        $seen = null;
        $tool = self::tool('t', function (array $arguments) use (&$seen) {
            $seen = $arguments;

            return '';
        });
        $body = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"t","arguments":{"0":"x","1":{"0":"y"}}}}';
        $response = self::send(self::server(['tools' => [$tool]]), $body);

        $this->assertFalse(self::json($response)['result']['isError']);
        $this->assertSame(['x', ['y']], $seen);
    }

    public function testKeyStartingWithNulIsAccepted(): void
    {
        $seen = null;
        $tool = self::tool('t', function (array $arguments) use (&$seen) {
            $seen = $arguments;

            return '';
        });
        $body = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"t","arguments":{"map":{"\u0000k":"v"}}}}';
        $response = self::send(self::server(['tools' => [$tool]]), $body);

        $this->assertFalse(self::json($response)['result']['isError']);
        $this->assertSame(['map' => ["\0k" => 'v']], $seen);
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

    public function testStructuredResultCarriesStructuredContentAndTheSameText(): void
    {
        $tool = self::tool('t', fn () => ToolResult::structured(['名' => 'a/b', '_meta' => ['totalCount' => 2]]));
        $result = self::json(self::legacy(self::server(['tools' => [$tool]]), 'tools/call', ['name' => 't']))['result'];

        $this->assertSame([
            'content' => [['type' => 'text', 'text' => '{"名":"a/b","_meta":{"totalCount":2}}']],
            'structuredContent' => ['名' => 'a/b', '_meta' => ['totalCount' => 2]],
            'isError' => false,
        ], $result);
    }

    public function testModernStructuredResultIsComplete(): void
    {
        $tool = self::tool('t', fn () => ToolResult::structured(['a' => 1]));
        $result = self::json(self::modern(self::server(['tools' => [$tool]]), 'tools/call', ['name' => 't']))['result'];

        $this->assertSame('complete', $result['resultType']);
        $this->assertSame(['a' => 1], $result['structuredContent']);
        $this->assertSame('{"a":1}', $result['content'][0]['text']);
        $this->assertFalse($result['isError']);
    }

    public function testEmptyStructuredResultIsAnObject(): void
    {
        $server = self::server(['tools' => [self::tool('t', fn () => ToolResult::structured([]))]]);

        foreach ([self::legacy($server, 'tools/call', ['name' => 't']), self::modern($server, 'tools/call', ['name' => 't'])] as $response) {
            $this->assertStringContainsString('"content":[{"type":"text","text":"{}"}],"structuredContent":{}', (string) json_encode($response->body));
        }
    }

    public function testDeepButEncodableStructuredResultIsSent(): void
    {
        $tool = self::tool('t', fn () => ToolResult::structured(['a' => self::nested(508)]));
        $response = self::legacy(self::server(['tools' => [$tool]]), 'tools/call', ['name' => 't']);

        $this->assertFalse(self::json($response)['result']['isError']);
        $this->assertNotFalse(json_encode($response->body));
    }

    public function testExceptionFromJsonSerializeReachesTheApp(): void
    {
        $row = new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new JsonException('corrupt column');
            }
        };
        $tool = self::tool('t', fn () => ['row' => $row]);

        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('corrupt column');
        self::legacy(self::server(['tools' => [$tool]]), 'tools/call', ['name' => 't']);
    }

    public function testToolExceptionWithInvalidUtf8IsSubstituted(): void
    {
        $tool = self::tool('t', fn () => throw new ToolException("Seat \xB1 not found"));
        $response = self::legacy(self::server(['tools' => [$tool]]), 'tools/call', ['name' => 't']);

        $this->assertSame("Seat \u{FFFD} not found", self::json($response)['result']['content'][0]['text']);
        $this->assertTrue(self::json($response)['result']['isError']);
    }

    public function testStructuredResultMustBeAnObject(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ToolResult::structured([1, 2]);
    }

    /**
     * @param Closure(): mixed $result
     */
    #[DataProvider('unencodableResults')]
    public function testUnencodableResultIsAnIsErrorResult(Closure $result): void
    {
        $server = self::server(['tools' => [self::tool('t', $result)]]);

        foreach ([self::legacy($server, 'tools/call', ['name' => 't']), self::modern($server, 'tools/call', ['name' => 't'])] as $response) {
            $this->assertSame(200, $response->status);
            $result = self::json($response)['result'];
            $this->assertTrue($result['isError']);
            $this->assertSame([['type' => 'text', 'text' => 'Tool result could not be encoded as JSON.']], $result['content']);
            $this->assertArrayNotHasKey('structuredContent', $result);
        }
    }

    /**
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function unencodableResults(): iterable
    {
        yield 'array with invalid UTF-8' => [fn () => ['name' => "\xB1\x31"]];
        yield 'array with NAN' => [fn () => ['v' => NAN]];
        yield 'structured with invalid UTF-8' => [fn () => ToolResult::structured(['_data' => [['name' => "\xB1"]]])];
        yield 'structured with INF' => [fn () => ToolResult::structured(['v' => INF])];
        yield 'string with invalid UTF-8' => [fn () => "\xB1"];
        yield 'structured nested too deep for the response' => [fn () => ToolResult::structured(['a' => self::nested(510)])];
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

    #[DataProvider('versions')]
    public function testUnknownToolIsNamed(bool $modern): void
    {
        $server = self::server(['tools' => [self::tool('t', fn () => '')]]);
        $response = $modern ? self::modern($server, 'tools/call', ['name' => 'nope']) : self::legacy($server, 'tools/call', ['name' => 'nope']);

        $this->assertRpcError($response, 200, -32602);
        $this->assertSame('Unknown tool: nope', self::json($response)['error']['message']);
    }

    #[DataProvider('versions')]
    public function testMalformedCallKeepsGenericMessage(bool $modern): void
    {
        $server = self::server(['tools' => [self::tool('t', fn () => '')]]);
        $params = ['name' => 't', 'arguments' => 'x'];
        $response = $modern ? self::modern($server, 'tools/call', $params) : self::legacy($server, 'tools/call', $params);

        $this->assertRpcError($response, 200, -32602);
        $this->assertSame('Invalid params.', self::json($response)['error']['message']);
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

    public function testAnnotationsAreListed(): void
    {
        $tool = self::annotated('stop', ['readOnlyHint' => false, 'destructiveHint' => true, 'title' => 'Stop it']);
        $tools = self::json(self::legacy(self::server(['tools' => [$tool]]), 'tools/list'))['result']['tools'];

        $this->assertSame(['readOnlyHint' => false, 'destructiveHint' => true, 'title' => 'Stop it'], $tools[0]['annotations']);
    }

    public function testAnnotationsAreListedOnModernRequests(): void
    {
        $tool = self::annotated('stop', ['readOnlyHint' => true]);
        $result = self::json(self::modern(self::server(['tools' => [$tool]]), 'tools/list'))['result'];

        $this->assertSame(['readOnlyHint' => true], $result['tools'][0]['annotations']);
        $this->assertSame('complete', $result['resultType']);
    }

    public function testToolsWithoutAnnotationsAreListedAsBefore(): void
    {
        $server = self::server(['tools' => [
            self::tool('plain', fn () => ''),
            self::annotated('empty', []),
            self::annotated('hinted', ['openWorldHint' => true]),
        ]]);
        $tools = self::json(self::legacy($server, 'tools/list'))['result']['tools'];

        $this->assertSame(['name', 'description', 'inputSchema'], array_keys($tools[0]));
        $this->assertSame(['name', 'description', 'inputSchema'], array_keys($tools[1]));
        $this->assertSame(['openWorldHint' => true], $tools[2]['annotations']);
    }

    public function testAnnotationsAreAnObjectOnTheWire(): void
    {
        $response = self::legacy(self::server(['tools' => [self::annotated('t', ['title' => 'T'])]]), 'tools/list');

        $this->assertStringContainsString('"annotations":{"title":"T"}', (string) json_encode($response->body));
    }

    /**
     * @param array<mixed> $annotations
     */
    #[DataProvider('invalidAnnotations')]
    public function testInvalidAnnotationsAreRefused(array $annotations, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        self::server(['tools' => [self::annotated('t', $annotations)]]);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalidAnnotations(): iterable
    {
        yield 'a list' => [[true], 'must be an associative array'];
        yield 'hint not a boolean' => [['readOnlyHint' => 'true'], 'Annotation "readOnlyHint" of MCP tool "t" must be a boolean'];
        yield 'title not a string' => [['title' => 5], 'Annotation "title" of MCP tool "t" must be a string'];
    }

    public function testUnknownAnnotationsPass(): void
    {
        $tool = self::annotated('t', ['futureHint' => 'x']);

        $this->assertSame(['futureHint' => 'x'], self::server(['tools' => [$tool]])->toolDefinitions()[0]['annotations']);
    }

    /**
     * An array nested $depth levels deep.
     *
     * @return array<mixed>
     */
    private static function nested(int $depth): array
    {
        $value = [];
        for ($i = 1; $i < $depth; ++$i) {
            $value = [$value];
        }

        return $value;
    }

    /**
     * @param array<mixed> $annotations
     */
    private static function annotated(string $name, array $annotations): McpTool
    {
        return new class($name, $annotations) implements McpTool, McpToolAnnotations {
            /**
             * @param array<mixed> $annotations
             */
            public function __construct(private string $name, private array $annotations)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function description(): string
            {
                return '';
            }

            public function inputSchema(): array
            {
                return Schema::object();
            }

            public function call(array $arguments, mixed $context): mixed
            {
                return '';
            }

            public function annotations(): array
            {
                return $this->annotations;
            }
        };
    }
}
