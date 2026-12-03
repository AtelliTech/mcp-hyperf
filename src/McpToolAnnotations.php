<?php

declare(strict_types=1);

namespace AtelliTech\Hyperf\Mcp;

/**
 * Optional: implement it next to {@see McpTool} to send MCP tool annotations in `tools/list`.
 *
 * Clients use the hints to decide whether to ask the user before calling the tool. They are
 * hints, not a security boundary: authorise in the tool itself.
 */
interface McpToolAnnotations
{
    /**
     * The MCP `ToolAnnotations` object, e.g. `['readOnlyHint' => true, 'destructiveHint' => false]`.
     * Keys: `title`, `readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`.
     * An empty array sends no `annotations`.
     *
     * @return array<string, mixed>
     */
    public function annotations(): array;
}
