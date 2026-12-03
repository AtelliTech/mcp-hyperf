# Changelog

Changes a user of this library can notice, newest first. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.1.1] - 2026-12-03

### Changed

- `tools/call` with a tool name the server doesn't have answers `-32602` with the message `Unknown tool: <name>` (was `Invalid params.`), and `prompts/get` with an unknown prompt `Unknown prompt: <name>`. The code and status are unchanged; a malformed `name` or `arguments` still gets `Invalid params.` (#23).

## [1.1.0] - 2026-12-03

### Added

- Protocol version `2025-11-25`, negotiated with `initialize` like `2025-06-18` (#5).
- Optional [tool annotations](https://github.com/AtelliTech/mcp-hyperf#tool-annotations) through `McpToolAnnotations` (#3).
- [`ToolResult::structured()`](https://github.com/AtelliTech/mcp-hyperf#structured-results) to send a result as `structuredContent` too (#4).
- [`allowed_origins`](https://github.com/AtelliTech/mcp-hyperf#allowed-origins) to check the exact `Origin` and stop DNS rebinding (#9).

### Changed

- `initialize` with a version the server doesn't support, or none, answers `2025-11-25` (was `2025-06-18`).

### Fixed

- An `MCP-Protocol-Version: 2025-11-25` header is accepted (was `400`) (#5).
- JSON objects with numeric keys (`{"0":"x"}`) in `params`, tool or prompt `arguments` and client capabilities are accepted (were `-32602`). Tools get them as PHP arrays with integer keys (#7).
- A tool result that can't be encoded as JSON (invalid UTF-8, `NAN`, `INF`) becomes an `isError` result instead of a `JsonException` thrown out of `handle()`. Invalid UTF-8 in a `ToolException` message is replaced with `U+FFFD` (#11).
- The `400` for an unsupported `MCP-Protocol-Version` header carries the request's `id` (was `null`) (#12).

### Security

- A `{var}` in a resource template no longer matches a value that decodes to contain `/` or `\`, or to a whole `.` or `..` segment. If you relied on that, use `{+var}` and check the value yourself (#10).
- Set `allowed_origins`. Left out, the server keeps v1.0.0's `Origin`/`Host` check, which doesn't stop DNS rebinding (#9).

## [1.0.0] - 2026-11-18

### Added

- Stateless MCP server over Streamable HTTP, mounted on a route of an existing Hyperf HTTP server: tools, prompts, and resources with fixed URIs or URI templates.
- Protocol versions `2025-06-18` (with `initialize`) and `2026-07-28` (per-request `_meta`, `server/discover`, caching hints), served on the same endpoint.
- `McpServerFactory` building the server from `config/autoload/mcp.php`, and `HttpResponder` for Hyperf responses.

[Unreleased]: https://github.com/AtelliTech/mcp-hyperf/compare/v1.1.1...HEAD
[1.1.1]: https://github.com/AtelliTech/mcp-hyperf/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/AtelliTech/mcp-hyperf/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/AtelliTech/mcp-hyperf/releases/tag/v1.0.0
