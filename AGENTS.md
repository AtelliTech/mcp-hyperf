# AGENTS.md

`atellitech/mcp-hyperf` is a PHP library: a stateless MCP server over the Streamable HTTP transport that apps mount on a route in their existing Hyperf HTTP server. It serves tools, prompts and resources. [README.md](README.md) is the user-facing documentation; keep it in sync with any public API change.

## Working here

- Reply to the user in Traditional Chinese (繁體中文, Taiwan usage). Code, comments, docs, commit messages, issues and pull requests are in English.
- Bugs and features start from a GitHub issue, in the version's milestone. Every change, docs included, lands through a pull request on its own branch (`feat/…`, `fix/…`, `docs/…`, `test/…`). Never push to `main`. A maintainer merges, with a squash; an agent never merges on its own.
- Commit subjects and PR titles: `type: Past-tense summary`, e.g. `fix: Echoed the request's id when …`. Types: `feat`, `fix`, `docs`, `test`, `chore`.
- Before committing, run `composer codetest` and `composer test`. Both must pass; CI runs the same checks.
- PR body: `## Summary` (what changes for a library user, with a request → response example when behaviour changes), `## Evidence` (which tests were added, red before and green after, and the full-run line `OK (N tests, M assertions)`), and `Closes #N`. Run a code review on the branch first and note its result in the PR.
- Public API or behaviour change → update README.md in the same PR, and add an entry under `## [Unreleased]` in CHANGELOG.md (Added / Changed / Fixed / Security), written for a library user: what they notice and what they have to do, with the issue number. Not the commit subject. Tests, CI and internal refactors get no entry.

## Commands

PHP runs on the host (PHP 8.3, no Docker).

```bash
composer install
vendor/bin/phpstan analyse                 # level 7, src/ only
vendor/bin/php-cs-fixer fix --dry-run --diff
composer test                              # phpunit
composer codetest                          # runs php-cs-fixer fix (rewrites files!) then phpstan
```

CI (`.github/workflows/ci.yml`) runs the cs-fixer dry run, phpstan and phpunit on PHP 8.3 for every pull request and every push to `main`.

## Tests

`tests/` checks behaviour the way a client sees it: each test builds `new McpServer(...)` with anonymous tools, prompts and resources from `McpTestCase` (`tool()`, `prompt()`, `resource()`, `template()`), sends a request through `handle()` (`legacy()` for `2025-11-25`/`2025-06-18`, `modern()` for a well-formed `2026-07-28` request with `_meta` and the mirrored headers, `send()` for anything raw) and asserts on the status and the JSON-decoded body (`json()`, `assertRpcError()`). One file per area: `TransportTest` (HTTP-level checks), `LegacyProtocolTest`, `ModernProtocolTest`, `ToolTest`, `PromptTest`, `ResourceTest`.

Every behaviour change comes with a test, on both protocol versions when it touches results. Not covered: `src/Hyperf/` (needs a Hyperf container) and `McpRequest::fromPsr()` (needs a PSR-7 implementation), so the tests build `McpRequest` directly.

## Layout

- `src/McpServer.php`: the whole protocol. It handles HTTP-level checks (Origin, Accept, body size), JSON-RPC parsing, version detection (`isModern()`), the 2026-07-28 `_meta` and header checks (`validateModern()`), and dispatch for `initialize`/`ping` (legacy), `server/discover` (modern), `tools/*`, `prompts/*` and `resources/*`.
- `src/McpRequest.php` / `src/McpResponse.php`: framework-neutral input and output. `McpResponse::$body === null` means an empty body.
- Extension points that apps implement: `McpTool`, `McpPrompt`, `McpResource` (fixed URI) and `McpResourceTemplate` (URI template). Optional interfaces a tool may add: `McpToolAnnotations` (`annotations` in `tools/list`). New tool features go in optional interfaces like this one, never as new `McpTool` methods.
- Value objects: `PromptArgument`, `PromptMessage`, `ResourceContents`, `ToolResult` (a tool result with `structuredContent`) and `Schema`, which builds JSON Schema objects.
- Exceptions: `ToolException` (tool error → `isError` result the model reads) and `McpException` (prompt/resource error → JSON-RPC error, code in `getCode()`).
- `src/Hyperf/`: the only Hyperf-dependent code. `McpServerFactory` builds the server from `config/autoload/mcp.php`, and `HttpResponder` converts `McpResponse` to a Hyperf response. `ConfigProvider` registers both and publishes `publish/mcp.php`.

## Design rules

- **Core stays framework-free.** Only `src/Hyperf/` and `ConfigProvider` may use Hyperf classes. The core depends on PSR interfaces only.
- **Stateless.** No sessions, no SSE streams, no server-initiated messages. `GET`/`DELETE` return 405. Don't add features that need state across requests, such as subscriptions or `listChanged` notifications, without discussing it first.
- **Auth is the app's job.** The app passes the authenticated user as `$context` to `handle()`, and every tool/prompt/resource receives it. Don't add auth logic here.
- **Backward compatibility.** This is a published library. Add new `McpServer` constructor parameters at the end, since callers may pass them by position. Don't change existing interface method signatures.
- **Capabilities.** `tools` is always advertised. `prompts`/`resources` are advertised only when some are registered.
- **Dual protocol versions.** `2025-11-25` and `2025-06-18` (legacy, `LEGACY_VERSIONS`, negotiated with `initialize` and handled identically) and `2026-07-28` (modern, `MODERN_VERSIONS`) are served on the same endpoint and chosen per request. Handlers take a `bool $modern` flag. Don't store it on the server object, because the instance is shared across coroutines. Legacy behaviour must not change. A deliberate change (a bug fix a client can notice) goes in CHANGELOG.md, with what a user has to do. Modern-only result fields (`resultType`, `_meta.serverInfo`, `ttlMs`/`cacheScope`) are added in `success()`.
- **Error codes.** HTTP-level failures use 4xx statuses. JSON-RPC errors for a valid request use HTTP 200: `-32602` invalid params (also unknown tool/prompt), `-32601` unknown method, and resource not found (`-32002` legacy, `-32602` modern). On modern requests, `_meta`/version/header failures return 400 (`-32602`, `-32022`, `-32020`), an unknown method returns 404, and `-32002` is never sent. Notifications (no `id`) get 202 with no body.

## Releasing

Semantic versioning, tags `vX.Y.Z` on `main`. Before tagging: every issue in the version's milestone is closed, CI on `main` is green, and README describes the released behaviour.

1. In a PR: rename `## [Unreleased]` in CHANGELOG.md to `## [X.Y.Z] - YYYY-MM-DD`, add a new empty `## [Unreleased]` above it, and update the compare links at the bottom.
2. After it merges, tag the merge commit and publish the release with that section as its notes:
   ```bash
   git tag -a vX.Y.Z -m vX.Y.Z <merge commit> && git push origin vX.Y.Z
   awk '/^## \[X.Y.Z\]/{f=1;next} /^## \[/{f=0} f' CHANGELOG.md > /tmp/notes.md
   gh release create vX.Y.Z --title vX.Y.Z --notes-file /tmp/notes.md --verify-tag
   ```
3. Packagist picks up the tag through the GitHub hook; check that the version appears on packagist.org. Close the milestone.

## Code conventions

- PHP ≥ 8.3, `declare(strict_types=1);` in every file, namespace `AtelliTech\Hyperf\Mcp`.
- Concrete classes are `final`, with `readonly` promoted properties. Value objects expose a `toArray()` that produces the MCP wire format, except `ToolResult`: it only carries the data, and `McpServer::callTool()` builds the result around it (text, `structuredContent`, `isError`).
- Add phpstan array shapes in docblocks (`@param array<string, mixed>`, `@return list<...>`). Code must pass level 7.
- Empty JSON objects must encode as `{}`, not `[]`. Use `new stdClass()`, as `Schema::object()` and `ping` do.
- `McpServer` compiles URI templates into regexes with the `#` delimiter, so escape `#` inside patterns (`[^/?\#]`).
- Style comes from `.php-cs-fixer.php` (PSR-2 + Symfony + PhpCsFixer rule sets). Run the fixer instead of formatting by hand.
