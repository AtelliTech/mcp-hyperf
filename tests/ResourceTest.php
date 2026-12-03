<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp\Tests;

use AtelliTech\Hyperf\Mcp\McpException;
use AtelliTech\Hyperf\Mcp\ResourceContents;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class ResourceTest extends McpTestCase
{
    public function testResourcesAndTemplatesAreListedSeparately(): void
    {
        $server = self::server(['resources' => [
            self::resource('app://limits', fn () => '', 'application/json', 'Quota limits.'),
            self::template('app://things/{id}', fn () => null),
            self::resource('app://bare', fn () => '', ''),
        ]]);

        $this->assertSame([
            ['uri' => 'app://limits', 'name' => 'Resource app://limits', 'description' => 'Quota limits.', 'mimeType' => 'application/json'],
            ['uri' => 'app://bare', 'name' => 'Resource app://bare'],
        ], self::json(self::legacy($server, 'resources/list'))['result']['resources']);
        $this->assertSame([
            ['uriTemplate' => 'app://things/{id}', 'name' => 'Template app://things/{id}', 'mimeType' => 'application/json'],
        ], self::json(self::legacy($server, 'resources/templates/list'))['result']['resourceTemplates']);
    }

    /**
     * @param list<array<string, string>> $expected
     */
    #[DataProvider('contents')]
    public function testFixedResourceIsRead(mixed $contents, array $expected): void
    {
        $seen = null;
        $resource = self::resource('app://r', function (mixed $context) use (&$seen, $contents) {
            $seen = $context;

            return $contents;
        });
        $result = self::json(self::legacy(self::server(['resources' => [$resource]]), 'resources/read', ['uri' => 'app://r'], context: 'me'))['result'];

        $this->assertSame(['contents' => $expected], $result);
        $this->assertSame('me', $seen);
    }

    /**
     * @return iterable<string, array{mixed, list<array<string, string>>}>
     */
    public static function contents(): iterable
    {
        yield 'string' => ['{"a":1}', [['uri' => 'app://r', 'mimeType' => 'text/plain', 'text' => '{"a":1}']]];
        yield 'text with its own type and URI' => [
            ResourceContents::text('x', 'text/markdown', 'app://r#part'),
            [['uri' => 'app://r#part', 'mimeType' => 'text/markdown', 'text' => 'x']],
        ];
        yield 'blob is base64' => [ResourceContents::blob("\x00\xff", 'image/png'), [['uri' => 'app://r', 'mimeType' => 'image/png', 'blob' => 'AP8=']]];
        yield 'list' => [
            [ResourceContents::text('a'), ResourceContents::blob('b')],
            [['uri' => 'app://r', 'mimeType' => 'text/plain', 'text' => 'a'], ['uri' => 'app://r', 'mimeType' => 'text/plain', 'blob' => 'Yg==']],
        ];
    }

    public function testEmptyMimeTypeIsLeftOut(): void
    {
        $server = self::server(['resources' => [self::resource('app://r', fn () => 'x', '')]]);

        $this->assertSame([['uri' => 'app://r', 'text' => 'x']], self::json(self::legacy($server, 'resources/read', ['uri' => 'app://r']))['result']['contents']);
    }

    /**
     * @param null|array<string, string> $variables
     */
    #[DataProvider('templateMatches')]
    public function testTemplateMatching(string $template, string $uri, ?array $variables): void
    {
        $seen = null;
        $server = self::server(['resources' => [self::template($template, function (string $u, array $v) use (&$seen) {
            $seen = [$u, $v];

            return 'found';
        })]]);
        $response = self::legacy($server, 'resources/read', ['uri' => $uri]);

        if ($variables === null) {
            $this->assertNull($seen);
            $this->assertRpcError($response, 200, -32002);

            return;
        }
        $this->assertSame([$uri, $variables], $seen);
        $this->assertSame([['uri' => $uri, 'mimeType' => 'application/json', 'text' => 'found']], self::json($response)['result']['contents']);
    }

    /**
     * @return iterable<string, array{string, string, null|array<string, string>}>
     */
    public static function templateMatches(): iterable
    {
        yield 'one segment' => ['app://things/{id}', 'app://things/42', ['id' => '42']];
        yield 'segment is URL-decoded' => ['app://things/{id}', 'app://things/a%20b', ['id' => 'a b']];
        yield 'decoded / is not a segment' => ['app://things/{id}', 'app://things/a%2Fb', null];
        yield 'decoded / in lower case is not a segment' => ['app://things/{id}', 'app://things/a%2fb', null];
        yield 'encoded traversal is not a segment' => ['app://files/{name}', 'app://files/..%2F..%2Fetc%2Fpasswd', null];
        yield '.. is not a segment' => ['app://files/{name}', 'app://files/..', null];
        yield 'encoded .. is not a segment' => ['app://files/{name}', 'app://files/%2E%2E', null];
        yield '. is not a segment' => ['app://files/{name}', 'app://files/.', null];
        yield 'decoded \ is not a segment' => ['app://files/{name}', 'app://files/..%5C..%5Csecret', null];
        yield 'raw \ is not a segment' => ['app://files/{name}', 'app://files/a\b', null];
        yield '.. is fine when the variable is part of a segment' => ['app://x/{id}.json', 'app://x/...json', ['id' => '..']];
        yield 'dots inside a segment are fine' => ['app://files/{name}', 'app://files/...', ['name' => '...']];
        yield 'segment stops at /' => ['app://things/{id}', 'app://things/a/b', null];
        yield 'segment stops at ?' => ['app://things/{id}', 'app://things/a?b', null];
        yield 'segment stops at #' => ['app://things/{id}', 'app://things/a#b', null];
        yield 'segment is not empty' => ['app://things/{id}', 'app://things/', null];
        yield 'reserved takes /' => ['file:///{+path}', 'file:///a/b%2Fc.txt', ['path' => 'a/b/c.txt']];
        yield 'reserved keeps decoded .. and /' => ['file:///{+path}', 'file:///..%2F..%2Fetc', ['path' => '../../etc']];
        yield 'two variables' => ['app://{org}/things/{id}.json', 'app://acme/things/7.json', ['org' => 'acme', 'id' => '7']];
        yield 'literal dots are not wildcards' => ['app://x/{id}.json', 'app://x/7Xjson', null];
        yield 'whole URI must match' => ['app://things/{id}', 'xapp://things/1', null];
    }

    public function testFixedUrisWinOverTemplates(): void
    {
        $server = self::server(['resources' => [
            self::template('app://things/{id}', fn () => 'template'),
            self::resource('app://things/1', fn () => 'fixed'),
        ]]);

        $this->assertSame('fixed', self::json(self::legacy($server, 'resources/read', ['uri' => 'app://things/1']))['result']['contents'][0]['text']);
    }

    public function testDecodedSlashFallsThroughToTheNextTemplate(): void
    {
        $server = self::server(['resources' => [
            self::template('app://files/{name}', fn () => 'segment'),
            self::template('app://files/{+path}', fn (string $uri, array $v) => "path {$v['path']}"),
        ]]);

        $this->assertSame('path a/b', self::json(self::legacy($server, 'resources/read', ['uri' => 'app://files/a%2Fb']))['result']['contents'][0]['text']);
    }

    #[DataProvider('notFoundCodes')]
    public function testRefusedSegmentIsNotFound(bool $modern, int $code): void
    {
        $server = self::server(['resources' => [self::template('app://files/{name}', fn () => 'found')]]);
        $uri = 'app://files/..%2Fsecret';
        $response = $modern ? self::modern($server, 'resources/read', ['uri' => $uri]) : self::legacy($server, 'resources/read', ['uri' => $uri]);

        $this->assertRpcError($response, 200, $code);
        $this->assertSame(['uri' => $uri], self::json($response)['error']['data']);
    }

    public function testTemplatesAreTriedInOrderAndNullFallsThrough(): void
    {
        $server = self::server(['resources' => [
            self::template('app://things/{id}', fn () => null),
            self::template('app://{kind}/{id}', fn (string $uri, array $v) => "second {$v['kind']}"),
            self::template('app://{kind}/{name}', fn () => 'third'),
        ]]);

        $this->assertSame('second things', self::json(self::legacy($server, 'resources/read', ['uri' => 'app://things/1']))['result']['contents'][0]['text']);
    }

    #[DataProvider('notFoundCodes')]
    public function testNotFoundCarriesTheUri(bool $modern, int $code): void
    {
        $server = self::server();
        $response = $modern ? self::modern($server, 'resources/read', ['uri' => 'app://none']) : self::legacy($server, 'resources/read', ['uri' => 'app://none']);

        $this->assertRpcError($response, 200, $code);
        $this->assertSame(['uri' => 'app://none'], self::json($response)['error']['data']);
    }

    /**
     * @return iterable<string, array{bool, int}>
     */
    public static function notFoundCodes(): iterable
    {
        yield 'legacy' => [false, -32002];
        yield 'modern' => [true, -32602];
    }

    #[DataProvider('thrownErrors')]
    public function testThrownMcpExceptionCarriesTheUri(bool $modern, McpException $exception, int $code): void
    {
        $server = self::server(['resources' => [self::template('app://things/{id}', fn () => throw $exception)]]);
        $params = ['uri' => 'app://things/x'];
        $response = $modern ? self::modern($server, 'resources/read', $params) : self::legacy($server, 'resources/read', $params);

        $this->assertRpcError($response, 200, $code);
        $this->assertSame($exception->getMessage(), self::json($response)['error']['message']);
        $this->assertSame(['uri' => 'app://things/x'], self::json($response)['error']['data']);
    }

    /**
     * @return iterable<string, array{bool, McpException, int}>
     */
    public static function thrownErrors(): iterable
    {
        yield 'legacy invalid params' => [false, McpException::invalidParams('id must be numeric'), -32602];
        yield 'legacy not found' => [false, McpException::resourceNotFound(), -32002];
        yield 'modern not found becomes invalid params' => [true, McpException::resourceNotFound(), -32602];
        yield 'modern custom code' => [true, new McpException('gone', -32001), -32001];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('invalidReads')]
    public function testInvalidReadsAreInvalidParams(array $params): void
    {
        $this->assertRpcError(self::legacy(self::server(), 'resources/read', $params), 200, -32602);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidReads(): iterable
    {
        yield 'no uri' => [[]];
        yield 'empty uri' => [['uri' => '']];
        yield 'uri not a string' => [['uri' => 1]];
    }

    /**
     * @param list<string> $specs
     */
    #[DataProvider('invalidRegistrations')]
    public function testInvalidRegistrationsAreRefused(array $specs, string $message): void
    {
        $resources = array_map(fn (string $spec) => str_starts_with($spec, 'r:')
            ? self::resource(substr($spec, 2), fn () => '')
            : self::template(substr($spec, 2), fn () => null), $specs);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        self::server(['resources' => $resources]);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function invalidRegistrations(): iterable
    {
        yield 'duplicate URI' => [['r:app://a', 'r:app://a'], 'Duplicate MCP resource URI'];
        yield 'duplicate template' => [['t:app://{id}', 't:app://{id}'], 'Duplicate MCP resource template'];
        yield 'duplicate variable' => [['t:app://{id}/{id}'], 'Duplicate variable "id"'];
        yield 'unsupported expression' => [['t:app://{?query}'], 'Unsupported expression'];
        yield 'unclosed brace' => [['t:app://{id'], 'Unsupported expression'];
    }

    public function testSameUriAsFixedAndTemplateIsAllowed(): void
    {
        $server = self::server(['resources' => [self::resource('app://a', fn () => ''), self::template('app://a', fn () => null)]]);

        $this->assertCount(1, $server->resourceTemplateDefinitions());
    }
}
