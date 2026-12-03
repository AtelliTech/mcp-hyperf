<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp\Tests;

use AtelliTech\Hyperf\Mcp\McpPrompt;
use AtelliTech\Hyperf\Mcp\McpRequest;
use AtelliTech\Hyperf\Mcp\McpResource;
use AtelliTech\Hyperf\Mcp\McpResourceTemplate;
use AtelliTech\Hyperf\Mcp\McpResponse;
use AtelliTech\Hyperf\Mcp\McpServer;
use AtelliTech\Hyperf\Mcp\McpTool;
use AtelliTech\Hyperf\Mcp\PromptArgument;
use AtelliTech\Hyperf\Mcp\ResourceContents;
use AtelliTech\Hyperf\Mcp\Schema;
use Closure;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Builds servers from anonymous tools, prompts and resources, sends JSON-RPC bodies through
 * {@see McpServer::handle()} and reads the response the way a client would (JSON decoded).
 */
abstract class McpTestCase extends TestCase
{
    protected const ACCEPT = 'application/json, text/event-stream';

    protected const MODERN = '2026-07-28';

    /**
     * @return iterable<string, array{bool}>
     */
    public static function versions(): iterable
    {
        yield 'legacy' => [false];
        yield 'modern' => [true];
    }

    /**
     * @param array<string, mixed> $options keys: version, instructions, tools, prompts, resources, maxBodySize, cacheTtlMs, cacheScope, allowedOrigins
     */
    protected static function server(array $options = []): McpServer
    {
        return new McpServer(
            name: 'Test',
            version: $options['version'] ?? '1.2.3',
            instructions: $options['instructions'] ?? '',
            tools: $options['tools'] ?? [],
            maxBodySize: $options['maxBodySize'] ?? McpServer::DEFAULT_MAX_BODY_SIZE,
            prompts: $options['prompts'] ?? [],
            resources: $options['resources'] ?? [],
            cacheTtlMs: $options['cacheTtlMs'] ?? 0,
            cacheScope: $options['cacheScope'] ?? 'private',
            allowedOrigins: $options['allowedOrigins'] ?? null,
        );
    }

    /**
     * Sends a raw request.
     *
     * @param array<string, mixed>|string $body a string is sent as is
     * @param array<string, string> $headers keys: method, accept, origin, host, version, mcpMethod, mcpName
     */
    protected static function send(McpServer $server, array|string $body, array $headers = [], mixed $context = null): McpResponse
    {
        return $server->handle(new McpRequest(
            $headers['method'] ?? 'POST',
            $headers['accept'] ?? self::ACCEPT,
            $headers['origin'] ?? '',
            $headers['host'] ?? 'example.com',
            $headers['version'] ?? '',
            is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR),
            $headers['mcpMethod'] ?? '',
            $headers['mcpName'] ?? '',
        ), $context);
    }

    /**
     * A legacy (2025-11-25 or 2025-06-18) request: no `_meta`, no version header unless given.
     *
     * @param null|array<string, mixed> $params
     * @param array<string, string> $headers
     */
    protected static function legacy(McpServer $server, string $method, ?array $params = null, array $headers = [], mixed $context = null): McpResponse
    {
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method];
        if ($params !== null) {
            $body['params'] = $params;
        }

        return self::send($server, $body, $headers, $context);
    }

    /**
     * A well-formed 2026-07-28 request: `_meta` plus the matching MCP-Protocol-Version, Mcp-Method and Mcp-Name headers.
     *
     * @param array<string, mixed> $params
     * @param array<string, string> $headers overrides the generated headers
     */
    protected static function modern(McpServer $server, string $method, array $params = [], array $headers = [], mixed $context = null): McpResponse
    {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => self::MODERN,
            'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
        ];
        $name = $params['name'] ?? $params['uri'] ?? '';

        return self::send($server, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $headers + [
            'version' => self::MODERN,
            'mcpMethod' => $method,
            'mcpName' => is_string($name) ? $name : '',
        ], $context);
    }

    /**
     * The body as the client decodes it.
     *
     * @return array<string, mixed>
     */
    protected static function json(McpResponse $response): array
    {
        self::assertNotNull($response->body);

        return json_decode(json_encode($response->body, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    protected static function assertRpcError(McpResponse $response, int $status, int $code): void
    {
        self::assertSame($status, $response->status);
        self::assertSame($code, self::json($response)['error']['code'] ?? null, (string) json_encode($response->body));
    }

    /**
     * @param Closure(array<string, mixed>, mixed): mixed $call
     * @param null|array<string, mixed> $schema
     */
    protected static function tool(string $name, Closure $call, ?array $schema = null): McpTool
    {
        return new class($name, $call, $schema ?? Schema::object()) implements McpTool {
            /**
             * @param array<string, mixed> $schema
             */
            public function __construct(private string $name, private Closure $call, private array $schema)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function description(): string
            {
                return "The {$this->name} tool.";
            }

            public function inputSchema(): array
            {
                return $this->schema;
            }

            public function call(array $arguments, mixed $context): mixed
            {
                return ($this->call)($arguments, $context);
            }
        };
    }

    /**
     * @param list<PromptArgument> $arguments
     * @param Closure(array<string, string>, mixed): mixed $get
     */
    protected static function prompt(string $name, array $arguments, Closure $get, string $description = ''): McpPrompt
    {
        return new class($name, $arguments, $get, $description) implements McpPrompt {
            /**
             * @param list<PromptArgument> $arguments
             */
            public function __construct(private string $name, private array $arguments, private Closure $get, private string $description)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function description(): string
            {
                return $this->description;
            }

            public function arguments(): array
            {
                return $this->arguments;
            }

            public function get(array $arguments, mixed $context): array|string
            {
                return ($this->get)($arguments, $context);
            }
        };
    }

    /**
     * @param Closure(mixed): (array<ResourceContents>|ResourceContents|string) $read
     */
    protected static function resource(string $uri, Closure $read, string $mimeType = 'text/plain', string $description = ''): McpResource
    {
        return new class($uri, $read, $mimeType, $description) implements McpResource {
            public function __construct(private string $uri, private Closure $read, private string $mimeType, private string $description)
            {
            }

            public function uri(): string
            {
                return $this->uri;
            }

            public function name(): string
            {
                return "Resource {$this->uri}";
            }

            public function description(): string
            {
                return $this->description;
            }

            public function mimeType(): string
            {
                return $this->mimeType;
            }

            public function read(mixed $context): array|ResourceContents|string
            {
                return ($this->read)($context);
            }
        };
    }

    /**
     * @param Closure(string, array<string, string>, mixed): (null|array<ResourceContents>|ResourceContents|string) $read
     */
    protected static function template(string $uriTemplate, Closure $read, string $mimeType = 'application/json'): McpResourceTemplate
    {
        return new class($uriTemplate, $read, $mimeType) implements McpResourceTemplate {
            public function __construct(private string $uriTemplate, private Closure $read, private string $mimeType)
            {
            }

            public function uriTemplate(): string
            {
                return $this->uriTemplate;
            }

            public function name(): string
            {
                return "Template {$this->uriTemplate}";
            }

            public function description(): string
            {
                return '';
            }

            public function mimeType(): string
            {
                return $this->mimeType;
            }

            public function read(string $uri, array $variables, mixed $context): array|ResourceContents|string|null
            {
                return ($this->read)($uri, $variables, $context);
            }
        };
    }
}
