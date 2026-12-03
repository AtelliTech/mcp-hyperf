<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp\Tests;

use AtelliTech\Hyperf\Mcp\McpException;
use AtelliTech\Hyperf\Mcp\PromptArgument;
use AtelliTech\Hyperf\Mcp\PromptMessage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class PromptTest extends McpTestCase
{
    public function testPromptsAreListedWithOptionalFieldsLeftOut(): void
    {
        $server = self::server(['prompts' => [
            self::prompt('review', [PromptArgument::make('id', 'ID of the thing', required: true), PromptArgument::make('tone')], fn () => '', 'Review a thing.'),
            self::prompt('bare', [], fn () => ''),
        ]]);

        $this->assertSame([
            ['name' => 'review', 'description' => 'Review a thing.', 'arguments' => [
                ['name' => 'id', 'description' => 'ID of the thing', 'required' => true],
                ['name' => 'tone', 'required' => false],
            ]],
            ['name' => 'bare'],
        ], self::json(self::legacy($server, 'prompts/list'))['result']['prompts']);
    }

    public function testStringBecomesOneUserMessage(): void
    {
        $server = self::server(['prompts' => [self::prompt('p', [], fn () => 'Hello', 'Says hello.')]]);
        $result = self::json(self::legacy($server, 'prompts/get', ['name' => 'p']))['result'];

        $this->assertSame([
            'description' => 'Says hello.',
            'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Hello']]],
        ], $result);
    }

    public function testMessagesAreSerialised(): void
    {
        $messages = [
            PromptMessage::user('u'),
            PromptMessage::assistant('a'),
            PromptMessage::resource('user', 'app://x', '{}', 'application/json'),
            PromptMessage::resource('assistant', 'app://y', 'text'),
            PromptMessage::content('user', ['type' => 'image', 'data' => 'AA==', 'mimeType' => 'image/png']),
        ];
        $server = self::server(['prompts' => [self::prompt('p', [], fn () => $messages)]]);
        $result = self::json(self::legacy($server, 'prompts/get', ['name' => 'p']))['result'];

        $this->assertArrayNotHasKey('description', $result);
        $this->assertSame([
            ['role' => 'user', 'content' => ['type' => 'text', 'text' => 'u']],
            ['role' => 'assistant', 'content' => ['type' => 'text', 'text' => 'a']],
            ['role' => 'user', 'content' => ['type' => 'resource', 'resource' => ['uri' => 'app://x', 'mimeType' => 'application/json', 'text' => '{}']]],
            ['role' => 'assistant', 'content' => ['type' => 'resource', 'resource' => ['uri' => 'app://y', 'mimeType' => 'text/plain', 'text' => 'text']]],
            ['role' => 'user', 'content' => ['type' => 'image', 'data' => 'AA==', 'mimeType' => 'image/png']],
        ], $result['messages']);
    }

    public function testMessageRoleMustBeUserOrAssistant(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PromptMessage::resource('system', 'app://x', '');
    }

    public function testGetReceivesArgumentsAndContext(): void
    {
        $seen = null;
        $prompt = self::prompt('p', [PromptArgument::make('id', required: true)], function (array $arguments, mixed $context) use (&$seen) {
            $seen = [$arguments, $context];

            return 'x';
        });
        self::legacy(self::server(['prompts' => [$prompt]]), 'prompts/get', ['name' => 'p', 'arguments' => ['id' => '7', 'extra' => 'y']], context: 'me');

        $this->assertSame([['id' => '7', 'extra' => 'y'], 'me'], $seen);
    }

    public function testArgumentsWithNumericKeysAreAccepted(): void
    {
        $seen = null;
        $prompt = self::prompt('p', [PromptArgument::make('0', required: true)], function (array $arguments) use (&$seen) {
            $seen = $arguments;

            return 'x';
        });
        $body = '{"jsonrpc":"2.0","id":1,"method":"prompts/get","params":{"name":"p","arguments":{"0":"7"}}}';
        $response = self::send(self::server(['prompts' => [$prompt]]), $body);

        $this->assertArrayHasKey('result', self::json($response));
        $this->assertSame([0 => '7'], $seen);
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('invalidGets')]
    public function testInvalidGetsAreInvalidParams(array $params): void
    {
        $prompt = self::prompt('p', [PromptArgument::make('id', required: true)], fn () => $this->fail('must not run'));

        $response = self::legacy(self::server(['prompts' => [$prompt]]), 'prompts/get', $params);

        $this->assertRpcError($response, 200, -32602);
        $this->assertStringNotContainsString('Unknown prompt', self::json($response)['error']['message']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidGets(): iterable
    {
        yield 'no name' => [['arguments' => ['id' => '1']]];
        yield 'required argument missing' => [['name' => 'p']];
        yield 'required argument null' => [['name' => 'p', 'arguments' => ['id' => null]]];
        yield 'argument not a string' => [['name' => 'p', 'arguments' => ['id' => 1]]];
        yield 'arguments a list' => [['name' => 'p', 'arguments' => ['1']]];
    }

    #[DataProvider('versions')]
    public function testUnknownPromptIsNamed(bool $modern): void
    {
        $server = self::server(['prompts' => [self::prompt('p', [], fn () => '')]]);
        $response = $modern ? self::modern($server, 'prompts/get', ['name' => 'nope']) : self::legacy($server, 'prompts/get', ['name' => 'nope']);

        $this->assertRpcError($response, 200, -32602);
        $this->assertSame('Unknown prompt: nope', self::json($response)['error']['message']);
    }

    public function testMissingRequiredArgumentIsNamed(): void
    {
        $prompt = self::prompt('p', [PromptArgument::make('id', required: true)], fn () => '');
        $error = self::json(self::legacy(self::server(['prompts' => [$prompt]]), 'prompts/get', ['name' => 'p']))['error'];

        $this->assertSame('Missing required argument "id".', $error['message']);
    }

    #[DataProvider('promptErrors')]
    public function testMcpExceptionBecomesAJsonRpcError(bool $modern, McpException $exception, int $code): void
    {
        $server = self::server(['prompts' => [self::prompt('p', [], fn () => throw $exception)]]);
        $response = $modern ? self::modern($server, 'prompts/get', ['name' => 'p']) : self::legacy($server, 'prompts/get', ['name' => 'p']);

        $this->assertRpcError($response, 200, $code);
        $this->assertSame($exception->getMessage(), self::json($response)['error']['message']);
    }

    /**
     * @return iterable<string, array{bool, McpException, int}>
     */
    public static function promptErrors(): iterable
    {
        yield 'legacy invalid params' => [false, McpException::invalidParams('bad id'), -32602];
        yield 'legacy not found' => [false, McpException::resourceNotFound(), -32002];
        yield 'legacy custom code' => [false, new McpException('teapot', -32001), -32001];
        yield 'modern not found becomes invalid params' => [true, McpException::resourceNotFound(), -32602];
        yield 'modern custom code' => [true, new McpException('teapot', -32001), -32001];
    }

    public function testDuplicatePromptNamesAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::server(['prompts' => [self::prompt('p', [], fn () => ''), self::prompt('p', [], fn () => '')]]);
    }
}
