<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp;

use InvalidArgumentException;
use stdClass;

/**
 * A tool result that also carries `structuredContent`. Return it from {@see McpTool::call()}.
 *
 * The client gets the data twice: as `structuredContent` and, for clients that only read
 * `content`, JSON encoded in one text block. Plain strings and arrays stay text only.
 */
final class ToolResult
{
    /**
     * @param array<string, mixed>|stdClass $structuredContent
     */
    private function __construct(public readonly array|stdClass $structuredContent)
    {
    }

    /**
     * @param array<mixed> $data a JSON object: an associative array. Only a top-level `[]` is sent as `{}`;
     *                           inside it, an empty map stays `[]` unless you pass `new stdClass()`. A map whose
     *                           keys are exactly 0..n-1 is a list to PHP and is refused: wrap it, e.g. `['_data' => $rows]`.
     *
     * @throws InvalidArgumentException when `$data` is a list
     */
    public static function structured(array $data): self
    {
        if ($data === []) {
            return new self(new stdClass());
        }
        if (array_is_list($data)) {
            throw new InvalidArgumentException('Structured tool content must be a JSON object, not a list.');
        }

        /** @var array<string, mixed> $data */
        return new self($data);
    }
}
