<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp\Tests;

use AtelliTech\Hyperf\Mcp\McpTool;
use AtelliTech\Hyperf\Mcp\McpToolAnnotations;
use AtelliTech\Hyperf\Mcp\Schema;

/**
 * @internal
 */
final class ToolAnnotationsTest extends McpTestCase
{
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
     * @param array<string, mixed> $annotations
     */
    private static function annotated(string $name, array $annotations): McpTool
    {
        return new class($name, $annotations) implements McpTool, McpToolAnnotations {
            /**
             * @param array<string, mixed> $annotations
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
