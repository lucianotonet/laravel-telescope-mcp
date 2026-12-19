<p align="center"><img height="43" src="./art/logo.svg" alt="Logo Laravel Telescope MCP"></p>

<p align="center">
  <a href="https://packagist.org/packages/lucianotonet/laravel-telescope-mcp"><img src="https://img.shields.io/packagist/v/lucianotonet/laravel-telescope-mcp.svg" alt="Latest Version on Packagist"></a>
  <a href="https://packagist.org/packages/lucianotonet/laravel-telescope-mcp"><img src="https://img.shields.io/packagist/dt/lucianotonet/laravel-telescope-mcp.svg" alt="Downloads"></a>
  <a href="https://github.com/lucianotonet/laravel-telescope-mcp/actions/workflows/tests.yml"><img src="https://github.com/lucianotonet/laravel-telescope-mcp/actions/workflows/tests.yml/badge.svg" alt="Tests"></a>
  <a href="LICENSE"><img src="https://img.shields.io/github/license/lucianotonet/laravel-telescope-mcp" alt="License"></a>
</p>

An extension for Laravel Telescope that exposes telemetry data via the Model Context Protocol (MCP) to AI assistants (e.g., Cursor, Claude, Copilot Chat). Ideal for developers who use Telescope to inspect application metrics and require quick, precise insights.

## Overview

Telescope MCP exposes all Laravel Telescope telemetry data via the Model Context Protocol (MCP), enabling AI assistants to directly access and analyze application metrics. This provides developers with instant insights into logs, slow queries, HTTP requests, exceptions, jobs, and more through natural language queries.

### Beyond the Telescope dashboard

On top of exposing every Telescope entry type, the package derives answers the Telescope dashboard itself does not offer — always from data Telescope already records, nothing invented:

- **Full picture in one call (`overview`)** — exact per-type counts of every stored row plus the index-visible count (Telescope hides earlier occurrences of a repeated exception family from its listings), top exception classes, the slowest request and failed jobs (jobs queued in the window whose status is failed) for a window (max span 366 days) in a single call, instead of five separate tool calls.
- **Hourly & daily trends (`stats`)** — exact SQL `GROUP BY` counts per entry type over `created_at` (range-filtered on its index, not memory-sampled) for post-deploy checks and incident spikes.
- **N+1 query detection (`queries --repeated true`)** — groups a request's queries by prepared-statement fingerprint (`hash`) and flags read statements running 5+ times with run count, total duration and originating `file:line`.
- **Per-user activity (`user`)** — filters `requests`, `exceptions`, `queries`, `logs` and `http-client` by Telescope's indexed `Auth:{id}` tag (supports numeric IDs, UUIDs and ULIDs).
- **Incident time windows (`since` / `until`)** — ask for the exact window ("exceptions between 15:00 and 16:00", "errors from the last 24 hours") instead of paging through recent entries and reading timestamps by eye.
- **Compact summaries (`mode: summary`)** — turns a 60KB list of rows into "22 requests: 68% 200, 14% 500, …" plus the three most recent examples, keeping every AI conversation lean.
- **Never skip anything silently** — every search reports how far back it scanned, flags when it hits the safety cap, and gives the `before` cursor to continue.

## Requirements

- PHP 8.3+
- Laravel 11, 12 or 13
- Laravel Telescope 5.0+
- Laravel MCP 0.5.3+, including 1.x

> [!NOTE]
> **Telescope ≥ 5.29** (released Nov 2026) requires **Laravel 12 or 13** only. On Laravel 11, Composer will resolve an older Telescope 5.x (≤ 5.28). This package keeps `laravel/telescope: ^5.0` and continues to support Laravel 11 with those older Telescope releases.

> [!IMPORTANT]
> The HTTP MCP endpoint is **not authenticated by default**. If you expose it online, enable authentication first (see "Secure Streamable HTTP in IDEs").

**Status**: ✅ **21 MCP tools fully operational and integrated**

### What's New

🔍 **Built for real incident triage — capabilities beyond the Telescope dashboard**

- `overview`: one-call incident picture (exact counts with index-visible breakdown, top exception classes, slowest request, failed jobs queued in the window, suggested next steps)
- `stats`: exact hourly/daily SQL counts per entry type for trend analysis
- `queries --repeated true`: automatic N+1 detection by prepared-statement fingerprint for any `request_id` or `path`
- `user`: filter `requests`, `exceptions`, `queries`, `logs` and `http-client` by authenticated user (`Auth:{id}` tag)
- `since`/`until` and `mode: summary`: timezone-aware incident windows and compact grouped breakdowns

See [CHANGELOG](CHANGELOG.md) for full details. (The v1.x architecture — official [Laravel/MCP](https://github.com/laravel/mcp) integration — is documented there too.)

## Quick Start
 
1. **Install the package:**
   ```bash
   composer require lucianotonet/laravel-telescope-mcp --dev
   ```
 
2. **Auto-configure your MCP client:**
   ```bash
   php artisan telescope-mcp:install
   ```
   > 💡 Automatically detects and configures: **Cursor**, **Claude Code**, **Windsurf**, **Cline**, **Gemini App**, **Antigravity**, **Codex**, and **OpenCode**.
 
3. **Restart your IDE/editor** and start using tools!
 
---
 
## Detailed Installation
 
### 1. Require Package
```bash
composer require lucianotonet/laravel-telescope-mcp --dev
```
 
### 2. Configure MCP Client
You can use the automatic installer or configure manually.
 
**Option A: Automatic Installation (Recommended)**
```bash
php artisan telescope-mcp:install
```
This command will:
- Detect installed MCP clients
- Generate the correct configuration file (`mcp.json`, `settings.json`, etc.)
- Set up the server in `stdio` mode
 
**Option B: Manual Configuration**
Add the following to your MCP client's configuration file:
 
```json
{
  "mcpServers": {
    "laravel-telescope": {
      "command": "php",
      "args": ["artisan", "telescope-mcp:server"],
      "cwd": "/path/to/your/project",
      "env": {
        "APP_ENV": "local"
      }
    }
  }
}
```
 
> [!IMPORTANT]
> **Antigravity users:** Antigravity does not support the `cwd` property. You must use the absolute path to `artisan` in the `args` array and it is recommended to add `"MCP_MODE": "stdio"` to the `env` object.
 
### 3. Verify Installation
Run the server manually to ensure it's working:
```bash
php artisan telescope-mcp:server
```
It should run silently (logging to stderr) and wait for JSON-RPC input.
 
---
 
## Manual Configuration per Assistant 

If you prefer to configure manually, add the following to your assistant's configuration file:

### Cursor, Windsurf, Cline
**File:** `mcp.json` or `cline_mcp_settings.json`
```json
{
  "mcpServers": {
    "laravel-telescope": {
      "command": "php",
      "args": ["artisan", "telescope-mcp:server"],
      "cwd": "/absolute/path/to/your/project",
      "env": {
        "APP_ENV": "local"
      }
    }
  }
}
```

### Claude Code (CLI)
You can configure via the `~/.claude/mcp.json` file (same format as Cursor) or via command:
```bash
claude mcp add -s local -t stdio laravel-telescope php artisan telescope-mcp:server
```

### Antigravity
**File:** `mcp_config.json` (Global configuration only)
```json
{
  "mcpServers": {
    "laravel-telescope": {
      "command": "php",
      "args": ["/absolute/path/to/your/project/artisan", "telescope-mcp:server"],
      "env": {
        "APP_ENV": "local",
        "MCP_MODE": "stdio"
      }
    }
  }
}
```

> **Tip (Streamable HTTP):** To connect to a running app over HTTP instead of `stdio` (for example `https://your-local-domain.test/telescope-mcp` or a remote endpoint), use `"url"` instead of `command`/`args`:
> ```json
> {
>   "mcpServers": {
>     "laravel-telescope": {
>       "url": "https://your-local-domain.test/telescope-mcp"
>     }
>   }
> }
> ```
> If you expose the HTTP endpoint publicly, enable authentication first (see "Secure Streamable HTTP in IDEs").

### OpenCode
OpenCode uses a different key and requires the absolute path to `artisan`.

**File:** `opencode.json`
```json
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "laravel-telescope": {
      "type": "local",
      "enabled": true,
      "command": ["php", "/absolute/path/to/your/project/artisan", "telescope-mcp:server"],
      "environment": {
        "APP_ENV": "local"
      }
    }
  }
}
```

### Codex (TOML)
**File:** `config.toml`
```toml
[mcpServers.laravel-telescope]
command = "php"
args = ["artisan", "telescope-mcp:server"]
cwd = "/absolute/path/to/your/project"

[mcpServers.laravel-telescope.env]
APP_ENV = "local"
```

## Troubleshooting (Stdio)

### PHP or Artisan not found
Ensure `php` is in your global PATH or use the absolute path to the PHP executable. On Windows, use double backslashes `\\` in JSON/TOML paths.

### Permissions
Ensure the AI assistant has permission to read/write in your Laravel project's `storage` directory, where Telescope stores the data.

### MCP Logs
If tools don't appear, check your assistant's error logs (e.g., Cursor Output > MCP). The command `php artisan telescope-mcp:server` should run without errors if executed manually in the terminal.

## Using MCP Inspector (Browser UI / HTTP)

If you want to test your server from the browser using `@modelcontextprotocol/inspector`, use HTTP transport with your MCP endpoint URL.

### 1. Start Inspector against a remote/public endpoint
```bash
npx -y @modelcontextprotocol/inspector --transport http --server-url "https://your-domain.com/telescope-mcp"
```

### 2. Start Inspector against a local HTTPS endpoint
If your local certificate is self-signed (common with `*.test` domains), disable TLS verification for Node in your current shell:
```bash
# PowerShell
$env:NODE_TLS_REJECT_UNAUTHORIZED='0'
npx -y @modelcontextprotocol/inspector --transport http --server-url "https://your-local-domain.test/telescope-mcp"
```

### 3. If default inspector ports are busy
Inspector uses ports `6274` (UI) and `6277` (proxy) by default. If you get "PORT IS IN USE":
```bash
# PowerShell
$env:CLIENT_PORT='6284'
$env:SERVER_PORT='6287'
npx -y @modelcontextprotocol/inspector --transport http --server-url "https://your-domain.com/telescope-mcp"
```

### 4. Optional auth headers
If your MCP route is protected by middleware, pass headers:
```bash
npx -y @modelcontextprotocol/inspector --transport http --server-url "https://your-domain.com/telescope-mcp" --header "Authorization: Bearer YOUR_TOKEN"
```

### 5. Quick health check
- `GET /telescope-mcp` returning `405` is expected.
- Use `POST /telescope-mcp` for MCP JSON-RPC requests.

## Secure Streamable HTTP in IDEs

This package now supports built-in bearer token authentication for the HTTP MCP endpoint.

### 1. Enable auth in Laravel (`.env`)
```dotenv
MCP_BEARER_TOKEN=replace-with-a-long-random-token
```

You can also use `TELESCOPE_MCP_BEARER_TOKEN` instead of `MCP_BEARER_TOKEN`.
Auth is automatically enabled when one of these token env vars is present.
If you prefer explicit control, set:
```dotenv
TELESCOPE_MCP_AUTH_ENABLED=true
```

Generate a token example:
```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

### 2. IDE UI mapping (Streamable HTTP)
For IDEs that ask fields like:
- `Name`
- `Streamable HTTP`
- `URL`
- `Bearer token env var`
- `Headers` / `Headers from environment variables`

Use:
- `Name`: `laravel-telescope-online` (or any name)
- `Transport`: `Streamable HTTP`
- `URL`: `https://your-domain.com/telescope-mcp`
- `Bearer token env var`: `MCP_BEARER_TOKEN`

If your IDE does not support "Bearer token env var", set headers manually:
- `Key`: `Authorization`
- `Value`: `Bearer <your-token>`

If your IDE supports "headers from env variables", prefer:
- `Key`: `Authorization`
- `Value`: `Bearer ${MCP_BEARER_TOKEN}`

### 3. Local and online examples
- Local URL: `https://your-local-domain.test/telescope-mcp`
- Online URL: `https://your-public-domain.com/telescope-mcp`

Reference: OpenAI Codex MCP docs (`https://developers.openai.com/codex/mcp/`).


## How to Use

Once connected, you can use the MCP tools directly in your AI assistant:

```bash
# List recent HTTP requests
@laravel-telescope-mcp requests --limit 5

# Details of a specific exception
@laravel-telescope-mcp exceptions --id 123456

# Find slow queries
@laravel-telescope-mcp queries --slow true --limit 10
```

## Usage Examples

### Direct MCP Tool Usage (Recommended)

Once connected, you can use the MCP tools directly in your AI assistant:

```bash
# List recent HTTP requests
@laravel-telescope-mcp requests --limit 5

# Get details of a specific exception
@laravel-telescope-mcp exceptions --id 123456

# Find slow database queries
@laravel-telescope-mcp queries --slow true --limit 10

# Check recent logs
@laravel-telescope-mcp logs --level error --limit 5

# Keep searching older client requests (filters read 100 at a time; the result gives the next before)
@laravel-telescope-mcp http-client --url api.example.com --before 15846737

# Exceptions from a specific incident window
@laravel-telescope-mcp exceptions --since "2026-02-24 15:00:00" --until "2026-02-24 16:00:00"

# Error logs from the last 24 hours (relative dates are parsed by Carbon)
@laravel-telescope-mcp logs --level error --since "-24 hours"

# Start incident triage with a single call
@laravel-telescope-mcp overview --since "-24 hours"

# Compact breakdown instead of a large list of exception rows
@laravel-telescope-mcp exceptions --mode summary --limit 50

# Detect N+1 queries on a slow request
@laravel-telescope-mcp queries --request_id 123456 --repeated true

# Filter activity by authenticated user
@laravel-telescope-mcp requests --user 7 --since "-1 hour"
```

### Time windows (`since` / `until`)

`exceptions`, `logs`, `queries`, `requests` and `http-client` accept `since` and
`until` on list calls. Any date Carbon can parse works: ISO-8601,
`2026-02-24 15:30:00`, `today`, `-24 hours`, `now - 1 day`. Both bounds are
inclusive and use the entry's own recorded time. A window walks Telescope's
entry pages until it passes `since` (up to 50 pages), so a narrow window is not
limited to the most recent 100 entries. Filters such as `level`, `slow` and
`status` still apply inside the window. The result says how far back the search
got and, when it did not reach `since`, which `before` cursor to pass to keep
going. `since`/`until` can't be combined with `id` or `request_id` lookups, nor
with the `path` lookup of `queries` (`requests` treats `path` as a filter and
accepts it); `groupBy` aggregation is not part of this feature.

### Compact summaries (`mode: summary`)

`requests`, `exceptions`, `queries`, `logs` and `http-client` accept an
optional `mode: summary` on list calls. It returns counts grouped by the field
that matters for that tool (exception class, log level, status code or SQL
shape), percentages and the three most recent examples, with a compact JSON
payload instead of every row. The default `mode: full` is unchanged, so clients
that parse the full table and JSON are not affected. Summaries also work with
the tools' filters and `request_id` lookups.

### Trend analysis (`stats`)

`stats` is an aggregation the Telescope dashboard does not offer: exact
hourly/daily counts per entry type, computed with a single SQL `GROUP BY`
over the entries table range-filtered on the indexed `created_at` column
(not memory-sampled). Useful for "exceptions per hour over the last 24h" and
rate checks after a deploy.

```
@laravel-telescope-mcp stats --group_by hour --since "-24 hours"
@laravel-telescope-mcp stats --group_by day --type exception
```

Parameters: `group_by` (`hour`/`day`, default `hour`), optional `type` filter,
and `since`/`until` (same date parsing as the time windows above; defaults to
the last 24 hours). Windows are shown in the application timezone; an explicit
offset or timezone in `since`/`until` is converted to it. The span is capped at
31 days for hourly buckets and 366 days for daily buckets. Windows starting
or ending inside a daylight-saving fallback hour in the application timezone
are rejected because stored timestamps are wall-clock strings; windows that
span the entire repeated hour are allowed (hourly output notes that both
occurrences share that bucket).

Counts follow Telescope's listing filter (`should_display_on_index = true`):
entries hidden from the index — such as older occurrences of a repeated
exception class, which Telescope collapses into its latest occurrence — are
excluded, so past buckets can undercount repeated exceptions.

### Natural Language Queries

* *"Show me the last 5 error logs from the application"*
* *"Identify SQL queries taking longer than 100ms"*
* *"Display all failed jobs from the last hour"*
* *"Summarize HTTP requests with 5xx status codes"*

The AI will automatically use the appropriate MCP tools to fetch and analyze the data.

## Available Tools

All 21 MCP tools are fully operational and provide structured responses with both human-readable text and JSON data.

| Tool | Status | Description | Key Parameters |
| ---- | ------ | ----------- | -------------- |
| **Overview** | ✅ | Full picture in one call: exact counts with index-visible breakdown, top exceptions, slowest request, failed jobs queued in window | `since`, `until` |
| **Stats** | ✅ | Aggregates entries into hourly/daily counts per type (trend analysis) | `group_by` (`hour`/`day`), `type`, `since`, `until` |
| **Requests** | ✅ | Records incoming HTTP requests | `id`, `limit`, `method`, `status`, `path`, `before`, `since`, `until`, `mode`, `user` |
| **Exceptions** | ✅ | Tracks application errors with stack traces | `id`, `request_id`, `limit`, `before`, `since`, `until`, `mode`, `user` |
| **Queries** | ✅ | Monitors database queries and detects N+1s (`repeated`) | `id`, `request_id`, `path`, `limit`, `slow` (boolean), `before`, `since`, `until`, `mode`, `user`, `repeated` (boolean) |
| **Logs** | ✅ | Records application logs with filtering | `id`, `limit`, `level`, `message`, `before`, `since`, `until`, `mode`, `user` |
| **HTTP Client** | ✅ | Monitors outgoing HTTP requests | `id`, `limit`, `method`, `status`, `url`, `before`, `since`, `until`, `mode`, `user` |
| **Mail** | ✅ | Monitors email operations | `id`, `limit`, `to`, `subject`, `before` |
| **Notifications** | ✅ | Records notification dispatches | `id`, `limit`, `channel`, `status`, `before` |
| **Jobs** | ✅ | Tracks queued job executions | `id`, `limit`, `status`, `queue`, `before` |
| **Events** | ✅ | Monitors event dispatches | `id`, `limit`, `name`, `before` |
| **Models** | ✅ | Tracks Eloquent model operations | `id`, `limit`, `action`, `model`, `before` |
| **Cache** | ✅ | Monitors cache operations | `id`, `limit`, `operation`, `key`, `before` |
| **Redis** | ✅ | Tracks Redis operations | `id`, `limit`, `command`, `before` |
| **Schedule** | ✅ | Monitors scheduled task executions | `id`, `limit` |
| **Views** | ✅ | Records view renders | `id`, `limit` |
| **Dumps** | ✅ | Records var_dump and dd() calls | `id`, `limit` |
| **Commands** | ✅ | Tracks Artisan command executions | `id`, `limit`, `command`, `status`, `before` |
| **Gates** | ✅ | Records authorization checks | `id`, `limit`, `ability`, `result`, `before` |
| **Batches** | ✅ | Lists and analyzes batch operations | `id`, `limit`, `status`, `name`, `before` |
| **Prune** | ✅ | Removes old Telescope entries | `hours` |

## Current Status & Features

### ✅ **MCP Integration Status**
- **21 MCP tools operational**: All major Telescope features plus `overview` and `stats` are accessible via MCP
- **Multi-client support**: Works out of the box with Cursor, Claude Code, Antigravity, Windsurf, Cline, Gemini App, Codex, and OpenCode
- **Structured responses**: Each tool returns both human-readable text and JSON data
- **Real-time data access**: Direct access to Telescope telemetry without HTTP requests

### 🚀 **Key Benefits**
- **No more cURL needed**: Use MCP tools directly in your AI assistant
- **Instant insights**: Get application metrics through natural language
- **Structured data**: Both readable summaries and programmatic access
- **Full Telescope coverage**: Access to all major monitoring features

### 📊 **Response Format**
Each MCP tool provides:
- **Human-readable output**: Formatted tables and summaries
- **JSON data**: Structured data for programmatic processing
- **MCP compliance**: Standard MCP response format

### 🔧 **Tool Capabilities**
- **List operations**: Get overviews with customizable limits
- **Detail views**: Drill down into specific entries by ID
- **Filtering**: Apply filters like status, level, time ranges
- **Performance metrics**: Track slow queries, failed jobs, errors

## Configuration

* **Authentication**: Use built-in bearer auth with `TELESCOPE_MCP_AUTH_ENABLED=true` and `MCP_BEARER_TOKEN` (or `TELESCOPE_MCP_BEARER_TOKEN`), or protect with Laravel middleware (`auth:sanctum`, `auth.basic`).
* **Endpoint Path**: Customize `TELESCOPE_MCP_PATH` or modify in `config/telescope-mcp.php`.
* **Middleware**: Set `TELESCOPE_MCP_MIDDLEWARE` as comma-separated list (e.g., `api,auth:sanctum`).
* **Logging**: Enable or disable internal MCP logging.
* **Timeouts & Limits**: Adjust request timeouts and payload limits as needed.

## Advanced

See `config/telescope-mcp.php` for:

* Custom middleware stacks
* Operation-specific settings
* Route and namespace overrides

## Performance & Monitoring

### **Real-time Insights**
- **HTTP Requests**: Monitor incoming traffic, response times, and status codes
- **Database Queries**: Track slow queries and optimize performance
- **Application Errors**: Get detailed stack traces and error context
- **Job Processing**: Monitor queue performance and failures
- **Cache Operations**: Track cache hit/miss ratios and performance

### **Data Retention**
- **Configurable limits**: Set appropriate limits for each tool based on your needs
- **Efficient queries**: Tools use optimized Telescope queries for fast responses
- **Memory management**: Responses are formatted efficiently for MCP clients

## Contributing

Contributions are welcome. Please submit issues or pull requests following our [CONTRIBUTING.md](/CONTRIBUTING.md) guidelines.

## License

Licensed under MIT. See [LICENSE](LICENSE) for details.
