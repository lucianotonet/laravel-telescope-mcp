---
name: laravel-telescope-mcp
description: Investigate Laravel runtime behavior through the real 21 Telescope MCP tools, with practical filtering and cross-correlation guidance.
compatible_agents:
  - Claude Code
  - Cursor
  - Codex
  - Cline
  - Windsurf
tags:
  - laravel
  - php
  - telescope
  - mcp
  - observability
---

# Laravel Telescope MCP

## Purpose
Use this skill when `lucianotonet/laravel-telescope-mcp` is installed and you need evidence-based debugging from Laravel Telescope data.

## Installation prerequisite (important)
Before using any tool from this skill, check whether the project already has `lucianotonet/laravel-telescope-mcp` installed.

If it is not installed, explicitly suggest this command first:

```bash
composer require lucianotonet/laravel-telescope-mcp --dev
```

Then suggest running:

```bash
php artisan telescope-mcp:install
```

Only proceed with tool-driven analysis after installation/configuration is complete.

## Start here: overview
When asked "what is going on?", run `overview` first (`since`/`until`, default last 24h, max span 366 days): exact per-type counts of every stored row plus the index-visible breakdown, top exception classes from index-visible entries, the slowest request and failed jobs queued in the window in one call. Then drill into the specific tools.

## Actual toolset (21 tools)
- `overview`
- `requests`
- `logs`
- `exceptions`
- `queries`
- `batches`
- `cache`
- `commands`
- `dumps`
- `events`
- `gates`
- `http-client`
- `jobs`
- `mail`
- `models`
- `notifications`
- `redis`
- `schedule`
- `views`
- `prune`
- `stats`

## Parameter guide

### Common patterns
- `id` (string): fetch a specific entry when you already have its ID.
- `limit` (integer, default 50; max 100 when enforced by implementation): cap result volume for focused analysis.
- `request_id` (string): correlate entries that belong to the same HTTP request/batch context (available in selected tools).
- `since` / `until` (string): inclusive time window on list calls of `requests`, `exceptions`, `queries`, `logs` and `http-client`. Anything Carbon can parse works (`2026-02-24 15:00:00`, `-24 hours`, `today`). Not valid with `id` or `request_id`; `path` is only excluded on `queries` (`requests` treats it as a filter).

### Request and performance analysis
- `requests`: `method`, `status`, `path`, `include_related`, `include_queries`, `before`, `since`, `until`.
- `queries`: `request_id`, `path`, `slow`, `before`, `since`, `until`.
- `views`: `request_id`.
- `http-client`: `method`, `status`, `url`, `before`, `since`, `until`.

### Errors and diagnostics
- `exceptions`: `request_id`, `since`, `until`.
- `logs`: `request_id`, `level`, `message`, `before`, `since`, `until`.
- `mode` (string, `full` by default; `summary` opt-in): on `requests`, `exceptions`, `queries`, `logs` and `http-client`, get counts by class/level/status/SQL shape plus three recent examples instead of the full rows. Use it first when a result set may be large, then drop it for the entries that matter.
- `user` (string): narrow `requests`, `exceptions`, `queries`, `logs` and `http-client` to entries made while the default guard had a user — Telescope records an `Auth:{id}` tag on every such entry. The value is whatever `getAuthIdentifier()` returns: number, UUID or ULID (numeric ids normalise leading zeros; other formats — an email as the identifier, or values longer than 64 characters — are refused). Combinable with other list filters; not valid with `id`, `request_id` or `path`. Note the coverage: background work and requests where the user is resolved on a non-default guard (e.g. Sanctum) may lack the tag and stay out of the results; a narrowed result names the tag it used, and an empty one says so too.
- `repeated` (boolean, opt-in, `queries` only): group the request's queries by their prepared-statement fingerprint (Telescope's recorded `hash`, placeholders intact — the stored `sql` has bindings already replaced) and flag read statements that ran 5+ times (likely N+1), with total time and the first originating `file:line`. The analysis covers every query of the request up to 1,000, regardless of the `slow` filter or display `limit`. Requires `request_id` or `path`; not with `mode=summary`.

### Request and performance analysis
- `requests`: `method`, `status`, `path`, `include_related`, `include_queries`, `before`, `mode`, `user`.
- `queries`: `request_id`, `path`, `slow`, `before`, `mode`, `user`, `repeated`.
- `views`: `request_id`.
- `http-client`: `method`, `status`, `url`, `before`, `mode`, `user`.

### Errors and diagnostics
- `exceptions`: `request_id`, `mode`, `user`.
- `logs`: `request_id`, `level`, `message`, `before`, `mode`, `user`.

### Queue and background processing
- `jobs`: `status`, `queue`, `before`.
- `batches`: `status`, `name`, `before`.
- `schedule`: list/detail supported via `id` and `limit`.
- `commands`: `command`, `status`, `before`.

### Domain and state changes
- `models`: `request_id`, `action`, `model`, `include_related`, `before`.
- `events`: `request_id`, `name`, `before`.
- `notifications`: `channel`, `status`, `include_related`, `before`.
- `mail`: `to`, `subject`, `include_related`, `before`.
- `gates`: `ability`, `result`, `before`.
- `cache`: `request_id`, `operation`, `key`, `before`.
- `redis`: `command`, `before`.

### Data retention
- `prune`: `hours` (default 24) to delete entries older than the window.

## Trend analysis
- `stats`: `group_by` (`hour`/`day`), `type` (optional entry type) and `since`/`until` (default last 24h). Exact SQL aggregation over the entries table — use for "exceptions per hour" style questions the other tools cannot answer. Counts follow Telescope's `should_display_on_index` filter, so repeated exception classes (collapsed into their latest occurrence) don't add to older buckets; explicit timezone offsets in `since`/`until` are converted to the app timezone.

## Recommended workflows

### 1) 5xx incident triage
1. Start with `exceptions` to identify exception classes and frequency.
2. Correlate with `requests` filtered by status/path.
3. Use `queries` when DB latency/contention is suspected.
4. Use `logs` for additional execution context.
5. Return: observed facts, hypothesis, concrete fix, and validation steps.

### 2) Slow endpoint investigation
1. Use `requests` to identify highest-duration executions for a path/method.
2. Use `queries` with `request_id` or `path` (and `slow=true` when useful).
3. Check `views`, `events`, `cache`, and `http-client` for secondary contributors.
4. Recommend targeted optimizations (indexes, eager loading, caching, N+1 reduction).

### 3) Queue reliability debugging
1. Use `jobs` and `batches` for failed/stuck workloads.
2. Correlate timestamps with `exceptions` and `logs`.
3. Validate external dependency behavior with `http-client`.
4. Suggest retry/backoff/timeout and idempotency improvements.

### 4) Authorization and side effects
1. Use `gates` to inspect allow/deny decisions.
2. Correlate business effects through `models`, `events`, `mail`, `notifications`, and `commands`.
3. Validate state/cache consistency using `redis` and `cache`.

## Operating rules
1. Start narrow: use specific filters and small `limit` first.
2. Corroborate root-cause hypotheses with at least two data sources.
3. Do not claim unsupported capabilities or unlisted tools.
4. Keep outputs actionable: evidence -> hypothesis -> fix -> validation.

## Anti-patterns
- Running broad, unfiltered queries before narrowing scope.
- Inferring root cause from a single entry.
- Proposing schema/infrastructure changes without `requests`/`queries` evidence.
- Referencing `telescope_*` tool names that do not exist in this package.

## References
- Package repository: https://github.com/lucianotonet/laravel-telescope-mcp
- Laravel Telescope docs: https://laravel.com/docs/telescope
- MCP Inspector: https://github.com/modelcontextprotocol/inspector
