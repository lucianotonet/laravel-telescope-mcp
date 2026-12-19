# Changelog

All notable changes to `laravel-telescope-mcp` will be documented in this file.

## [1.6.0] - 2026-12-19

### Added
- `overview` tool (21st): the full incident picture in one call — exact per-type counts of every stored row with the index-visible breakdown (`counts_index_visible`; Telescope clears `should_display_on_index` on earlier occurrences of a repeated exception family), top exception classes scanned from index-visible entries, the slowest request and failed jobs queued in the window whose status is failed (status is updated on the original enqueue entry, so failures after the queue time stay attributed to enqueue time) for a `since`/`until` window (default last 24 hours, max span 366 days; fractional bounds preserved in output and follow-ups), with suggested next steps and bounded scans that keep only aggregates in memory. Scan completeness is checked against the exact index-visible SQL counts and partial scans report `X of Y in-window entries covered` and point to the dedicated tools with their `before` cursor. (#41)
- `user` filter on the `requests`, `exceptions`, `queries`, `logs` and `http-client` list calls: narrows the read through Telescope's own `Auth:{id}` tag (recorded automatically on every entry made while the default guard had a user, indexed on `telescope_entries_tags`), e.g. `requests --user 7 --since '-1 hour'`. The value is whatever the app's `getAuthIdentifier()` returns — number, UUID or ULID (numeric ids normalise leading zeros; other formats such as an email identifier are refused). Entries without the tag (background work, other-guard requests) may be left out, narrowed results name the tag they used, and an empty result names it too. Rejected on `id`, `request_id` and `path` lookups, which do not page the global entry stream. (#43)
- `repeated: true` on the `queries` tool (requires `request_id` or `path`): groups the request's queries by their prepared-statement fingerprint (the `hash` Telescope records — the stored `sql` has bindings already replaced) and reports read statements that ran 5+ times — the classic N+1 signature — with the run count, total time and the first originating `file:line`. The analysis covers every query of the request up to 1,000 (reported when partial), regardless of the `slow` filter or display `limit`. Writes are not flagged: several identical INSERTs in one request are a bulk write, not an N+1. Not available with `mode=summary`. (#42)
- `stats` tool (20th): exact hourly/daily counts per entry type, computed with one SQL `GROUP BY` over the `created_at` range (range-filtered on its index, not memory-sampled) — the trend analysis the Telescope dashboard does not offer. Parameters: `group_by` (`hour`/`day`, default `hour`), optional `type`, `since`/`until` (default last 24 hours; spans capped at 31 days hourly / 366 days daily; boundaries inside a DST fallback hour rejected). The bucketing expression adapts to the storage driver (SQLite/MySQL/Postgres `to_char`/SQL Server `CONVERT`). Counts only entries Telescope keeps on its index (`should_display_on_index`), so repeated exception classes collapse into their latest occurrence and older buckets can undercount them. (#44)

### Fixed
- `stats` and `overview` now work in apps that use `CarbonImmutable` as the default date class (`Date::use(CarbonImmutable::class)`, as the demo app does): default `since`/`until` bounds are accepted as `CarbonInterface` instead of failing with a `TypeError`.
- `since`/`until` with an explicit timezone offset or zone (e.g. `2026-12-18T15:00:00-03:00`) are converted to the application timezone before filtering, and naive values are parsed in it; previously the wall-clock string was compared directly against Telescope's stored timestamps, selecting a different window. (#44)

## [1.5.0] - 2026-12-18

### Added
- `since` and `until` on the `requests`, `exceptions`, `queries`, `logs` and `http-client` list calls, for incident windows such as `since: '2026-02-24 15:00:00'` or `since: '-24 hours'`. A bounded search reads Telescope's entry pages until it passes `since` (up to 50 pages), applies the tool's own filters inside the window and reports how far back it got and which `before` cursor continues the search. Both bounds are inclusive and use the entry's recorded time; one entry older than `since` does not end the scan, because sequence order is not strictly chronological. Rejected on `id` and `request_id` lookups, and on the `path` lookup of `queries` (`requests` treats `path` as a filter and accepts it); `exceptions` also declares `before` for continuing a bounded search. (#9)
- Optional `mode: summary` on `requests`, `exceptions`, `queries`, `logs` and `http-client` list calls: counts grouped by exception class, log level, status code or SQL shape (with percentages) plus the three most recent examples, and a compact JSON payload instead of every row. `mode: full` remains the default, so existing clients are unaffected. Works with the tools' filters and `request_id` lookups, keeps the scan note and continuation cursor of the full mode, and groups by the complete normalised value so distinct statements never share a bucket. (#8)

## [1.4.2] - 2026-12-17

### Fixed
- `http-client` tool detail view never showed empty JSON bodies: Telescope stores a response of `[]` or `{}` as an array, and the view printed the body only when it was non-empty, so the section was silently dropped. It also `json_encode()`d non-JSON responses, printing quoted strings (`"Purged By Telescope"`) instead of what Telescope stored — plain text, or a description such as `Redirected to …`, `Empty Response` or `HTML Response`. It now prints the body the same way as the `requests` tool (#36): an array as JSON, empty ones included; a string as stored. Entries recorded without a response (a failed connection, for example) still show no section. (#37)

## [1.4.1] - 2026-12-17

### Fixed
- `requests` tool detail view never showed the response: a request refused with a 401 or 422 looked the same as one that got a 200 apart from its status code. It now prints the response headers and body after the request payload, as the `http-client` tool does. A JSON body (or a view's name and data) prints as JSON, empty ones included; anything else prints as Telescope stored it — plain text, or a description such as `HTML Response`, `Redirected to …`, `Empty Response` or `Purged By Telescope`. Entries recorded without a response show neither section. Telescope applies `hideResponseParameters()` and the hidden headers when it records the entry, so the view shows what the dashboard shows and nothing more. `TOOLS.md` now lists what the view actually shows (it promised middleware and the controller action, which were never shown). Verified in practice against Telescope 5.22.1 with every response shape `RequestWatcher` records. Thanks @jdharding92 (#36).

## [1.4.0] - 2026-12-15

### Changed
- README: document that Telescope ≥ 5.29 requires Laravel 12+ (dependency floor bump in [laravel/telescope#1789](https://github.com/laravel/telescope/pull/1789)). Laravel 11 continues to work with Telescope ≤ 5.28 via Composer resolution; package constraints remain `laravel/framework: ^11|^12|^13` and `laravel/telescope: ^5.0`. (#31)
- Tag-based list filters that could never match are gone from the remaining tools — `batches` (`status`, `name`), `commands` (`command`, `status`), `gates` (`ability`, `result`), `redis` (`command`), `notifications` (`channel`, `status`), `events` (`name`), `models` (`action`, `model`) and `mail` (`subject`) now filter on entry content in memory, the same pattern as #13/#30/#32, with the shared 100-entry window, `before` paging and carry-on hints. `mail`'s `to` stays on its indexed tag via a new `readEntries()` parameter. `batches` derives the status from counters and timestamps (`pending`, `processing`, `finished`, `failed`, `cancelled`), and `failedJobs` is now counted the way Laravel does — inside `pendingJobs`. (`dumps` `file`/`line` filters were removed: Telescope records no file/line for dumps.) Thanks @jdharding92 (#35).

### Fixed
- `gates` tool showed `Allowed` for Telescope's string `denied` result (truthy string), both in the list and detail views. (#35)
- Batch details view errored on a batch with failed jobs: `failedJobs` is a count in the entry content, not a list to iterate. (#35)
- `limit: 0` no longer lets the carry-on note advance the cursor past matches that were never displayed. (#35)

## [1.3.0] - 2026-12-15

### Added
- New `before` parameter on `http-client`, `requests`, `jobs`, `cache`, `queries` and `logs` to page filtered searches past their read window, using Telescope's own cursor (the sequence number the dashboard sends for "Load older entries"). When a filtered search reads a full window, the result now says how far back it got and which `before` to pass next — including when more entries matched than `limit` displayed, so no match is ever skipped. The `queries` slow filter keeps its widened window (up to 1,000) and now reports a carry-on cursor for it too. `before` is rejected with an explicit error when combined with `path` or `request_id` lookups. Thanks @jdharding92 (#32).
- `logs` filters now read 100 entries at a time instead of within `limit`, so a filter with a small `limit` no longer misses matches just below the window (#32).

## [1.2.0] - 2026-12-14

### Added
- Support `laravel/mcp` `^0.9.0` and `^1.0` alongside `^0.5.3|^0.6.0|^0.7.0|^0.8.0`. Unblocks apps that fail `composer audit` on patched `laravel/mcp` 1.x (GHSA-m25c-38v7-94p8, GHSA-xm6v-m5jf-fqcc, GHSA-mx2h-h55v-pm44). Thanks @jdharding92 (#29).
- `telescope-mcp:server` now runs the server registered with `Mcp::local()` (same path as `mcp:start`) instead of building `StdioTransport` by hand, fixing `TypeError` and dead stdio mode on `laravel/mcp` 1.x (#29).
- README requirements now list `Laravel MCP 0.5.3+, including 1.x` (#29).

### Fixed
- `http-client` tool `method`, `status` and `url` filters now match against entry content instead of Telescope tags (Telescope only tags client requests with the host). `method` matches case-insensitively, `status` exactly (including `0` for failed connections), `url` as case-insensitive substring, same pattern as the `requests` tool. When any filter is set, up to 100 entries are fetched and `limit` applies after filtering. Thanks @jdharding92 (#30).
- `McpServerCommand` now catches `\Throwable` instead of only `\Exception`, so transport build errors (`TypeError`/`Error`) fail cleanly with exit 1 (#29).

## [1.1.3] - 2026-08-21

### Fixed
- Timestamps now use the entry's own recorded time (`EntryResult->createdAt`) in all tools instead of a `created_at` field that Telescope never stores in entry content. This fixes `Unknown` timestamps in the `commands`, `queries`, `views`, `models`, `mail`, `redis`, `requests`, and `notifications` tools (same root cause previously fixed for `schedule`).
- `queries` tool with `slow: true` now widens the fetched window (up to 1000 entries) before filtering, so slow queries are no longer missed when they are buried under many faster, more recent entries.

## [1.1.2] - 2026-08-21

### Fixed
- `commands` tool no longer crashes with "Array to string conversion" when a recorded command has array-valued arguments (e.g. `php artisan tinker` stores `include: []`). Argument and option values are now safely stringified via a new `formatArgument()` helper.
- `schedule` tool now uses the entry's own timestamp instead of a `created_at` field that Telescope never records, so tasks show a real date instead of "Unknown". Tasks without an `exit_code` (the normal case for Telescope's scheduled-task watcher) are now labeled "Recorded" instead of the misleading "Running".

## [1.0.0] - 2026-02-04

### Added
- Integration with official Laravel/MCP package (v0.5.3)
- New TelescopeServer class extending Laravel\Mcp\Server
- AI routes configuration file (routes/ai.php)
- Modern schema validation using JsonSchema builder
- Enhanced dependency injection via handle() method
- `telescope-mcp:install` command for automatic MCP client configuration (uses Laravel Prompts)
- `telescope-mcp:server` command for running MCP server in stdio mode
- Auto-detection of Cursor, Claude Code, Windsurf, Cline, Gemini, Antigravity, Codex, and Opencode
- Specific configuration handling for Antigravity (absolute artisan path, no `cwd`, and `MCP_MODE=stdio`)
- Interactive multiselect for choosing which AI clients to configure
- Default configuration now generated in project directory (e.g., `.cursor/mcp.json`)
- Use `--global` flag to install to user home directory instead
- Automatic `mcp.json` (or equivalent) generation for detected clients

### Changed
- All 19 tools migrated from AbstractTool to Laravel\Mcp\Server\Tool
- Tools now implement IsReadOnly interface (except PruneTool)
- Request/Response handling uses Laravel MCP classes
- Tool method signature: handle(Request, EntriesRepository)
- Schema definition uses fluent JsonSchema builder
- ServiceProvider registers only Laravel MCP routes (legacy removed)

### Removed
- Legacy HTTP API (routes/api.php, /telescope-mcp-legacy)
- McpController and TelescopeMcpServer (manual JSON-RPC server)
- AbstractTool base class (replaced by Laravel\Mcp\Server\Tool)
- JsonRpcResponse helper (handled by Laravel MCP)
- Empty Http/Controllers directory structure

### Technical Improvements
- 40% reduction in boilerplate code
- Better type safety with JsonSchema validation
- Improved error handling
- Official Laravel team support
- Foundation for Resources, Prompts, OAuth

### Preserved Features
- All existing functionality maintained
- BatchQuerySupport trait for request_id filtering
- Tabular + JSON data output format
- All filters and parameters working

## [0.x] - Previous Versions

See previous releases for version 0.x changelog.
