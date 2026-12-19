# Telescope MCP Tools Reference

Complete parameter documentation for all 21 MCP tools. Each tool queries Laravel Telescope's recorded entries.

**Global constraints:** All `limit` parameters cap at 100. All tools return combined human-readable (ASCII table) and structured (JSON) output.

**Time windows:** `requests`, `exceptions`, `queries`, `logs` and `http-client` accept inclusive `since` / `until` on list calls. Dates are parsed by Carbon (`2026-02-24 15:00:00`, `-24 hours`, `today`). The search reads pages back to `since` (up to 50) and reports the next `before` cursor when it stops early. Not valid with `id` or `request_id`; the `path` lookup of `queries` is excluded too (`requests` treats `path` as a filter and accepts it).

**User filter:** the same five tools accept `user` (the value `getAuthIdentifier()` returns: number, UUID or ULID; numeric ids normalise leading zeros, and other formats such as an email identifier or values over 64 characters are refused) on list calls, resolved through the `Auth:{id}` tag Telescope records on every entry made while the default guard had a user. Index-backed, combinable with other list filters, not valid with `id`, `request_id` or `path`. Coverage note: background work and other-guard requests **may** lack the tag (a console command authenticating via `onceUsingId()` does get tagged); narrowed results name the tag they used.
**Compact output:** `requests`, `exceptions`, `queries`, `logs` and `http-client` accept `mode: summary` on list calls: counts grouped by class/level/status/SQL shape plus three recent examples, with a compact JSON payload. `mode: full` (the default) keeps the existing table and complete JSON.

---

## overview

Full picture of Telescope activity for a window in one call: exact per-type counts (SQL), top exception classes, the slowest request and failed jobs.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `since` | string | −24 hours | Start of the window (Carbon-parsable) |
| `until` | string | now | End of the window (Carbon-parsable) |

**Note:** `counts` are exact SQL counts of every stored row in the window; `counts_index_visible` is the subset Telescope keeps on its index (`should_display_on_index`, matching Telescope listings). Earlier occurrences of a repeated exception family may be hidden from the index, so text shows both when they differ and the top exception classes are derived from index-visible entries. Failed jobs are jobs **queued in the window** whose status is failed — Telescope updates status on the original enqueue entry, so a failure later than the queue time stays attributed to enqueue time. The derived parts scan entries until exhaustion or the safety cap, keep only aggregates in memory, and compare coverage against the index-visible counts; partial scans say `X of Y in-window entries covered` (or note an unverified probe) and point to the dedicated tool (`before` cursor) to page further back. Window spans are capped at 366 days. JSON includes `counts_index_visible` and `exceptions_index_visible_total` alongside the top 5 so percentages can be recomputed.

**When to use:** the first call in any incident triage, before drilling into specific tools.

---

## requests

Lists and analyzes HTTP requests recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific request to view details |
| `limit` | integer | 50 | Maximum number of requests to return |
| `method` | string | — | Filter by HTTP method (GET, POST, PUT, DELETE, etc.) |
| `status` | integer | — | Filter by HTTP status code (200, 404, 500, etc.) |
| `path` | string | — | Filter by request path |
| `include_related` | boolean | true | Include summary of related entries (logs, queries, exceptions, etc.) |
| `include_queries` | boolean | false | Include detailed queries associated with this request (max 10) |
| `before` | integer | — | Only requests recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 requests at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching |
| `since` | string | — | Only requests recorded at or after this date (Carbon-parsable). Can't be combined with `id` |
| `until` | string | — | Only requests recorded at or before this date (Carbon-parsable). Can't be combined with `id` |
| `mode` | string | full | `summary` returns counts by status code plus three recent examples instead of the full table and JSON |
| `user` | string | — | Only requests made by this authenticated user ID (number, UUID or ULID; uses the `Auth:{id}` tag). Can't be combined with `id` |

**When to use:** Investigating HTTP traffic, finding specific endpoints, understanding request lifecycle.

**Detail view (with `id`):** Shows method, URI, status, duration, request headers and payload, response headers and body, and optionally a batch summary of all related entries.

---

## logs

Lists and analyzes log entries recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of the specific log entry to view details |
| `request_id` | string | — | Filter logs by request ID (uses batch_id grouping) |
| `limit` | integer | 50 | Maximum number of log entries to return |
| `level` | string | — | Filter by log level. Enum: `debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency` |
| `message` | string | — | Filter by log message content (case-insensitive partial match) |
| `before` | integer | — | Only log entries recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 log entries at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching. Can't be combined with `request_id` |
| `since` | string | — | Only logs recorded at or after this date (Carbon-parsable). Can't be combined with `id` or `request_id` |
| `until` | string | — | Only logs recorded at or before this date (Carbon-parsable). Can't be combined with `id` or `request_id` |
| `mode` | string | full | `summary` returns counts by level plus three recent examples instead of the full table and JSON |
| `user` | string | — | Only logs recorded under this authenticated user ID (number, UUID or ULID; uses the `Auth:{id}` tag). Can't be combined with `id` or `request_id` |

**When to use:** Reviewing application log output, filtering by severity, finding logs from a specific request.

**Detail view (with `id`):** Shows level, message, and full context data.

---

## exceptions

Displays exceptions recorded by Telescope with complete error details.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific exception to view details |
| `request_id` | string | — | Filter exceptions by request ID (uses batch_id grouping) |
| `limit` | integer | 50 | Maximum number of exceptions to return |
| `since` | string | — | Only exceptions recorded at or after this date (Carbon-parsable). Can't be combined with `id` or `request_id` |
| `until` | string | — | Only exceptions recorded at or before this date (Carbon-parsable). Can't be combined with `id` or `request_id` |
| `mode` | string | full | `summary` returns counts by exception class plus three recent examples instead of the full table and JSON |
| `user` | string | — | Only exceptions recorded under this authenticated user ID (number, UUID or ULID; uses the `Auth:{id}` tag). Can't be combined with `id` or `request_id` |

**When to use:** Investigating application errors, viewing stack traces, finding exceptions from specific requests.

**Detail view (with `id`):** Shows exception class, message, file, line, full stack trace (file/line/function for each frame), and context data.

---

## queries

Lists and analyzes database queries recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific database query to view details. **Caution:** do not pass a request ID here |
| `path` | string | — | Get queries for the most recent request matching this path (e.g., `/api/users`) |
| `request_id` | string | — | Filter queries by a specific request ID |
| `limit` | integer | 50 | Maximum number of queries to return |
| `slow` | boolean | false | Filter only slow queries (>100ms) |
| `before` | integer | — | Only queries recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. `slow` reads up to 1,000 queries at a time; when that window is full, the result gives the number to pass here to keep searching. Can't be combined with `path` or `request_id` |
| `since` | string | — | Only queries recorded at or after this date (Carbon-parsable). Can't be combined with `id`, `path` or `request_id` |
| `until` | string | — | Only queries recorded at or before this date (Carbon-parsable). Can't be combined with `id`, `path` or `request_id` |
| `mode` | string | full | `summary` returns counts by SQL shape plus three recent examples instead of the full table and JSON |
| `user` | string | — | Only queries recorded under this authenticated user ID (number, UUID or ULID; uses the `Auth:{id}` tag). Can't be combined with `id`, `path` or `request_id` |
| `repeated` | boolean | false | Group the request's queries by their prepared-statement fingerprint and report read statements that ran 5+ times (likely N+1) with total time and the first `file:line`. The analysis covers every query of the request (up to 1,000). Requires `request_id` or `path`; not with `mode=summary` |

**Priority:** `path` > `request_id` > generic list.

**Smart fallback:** If `id` is provided but not found as a query entry, the tool checks if it's a request ID and returns queries for that request instead.

**When to use:** Debugging N+1 problems, finding slow queries, understanding database load for a request.

**Detail view (with `id`):** Shows full SQL, bindings, duration (ms), connection, source file/line, and backtrace (first 5 frames).

---

## batches

Lists and analyzes job batch operations recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific batch operation |
| `limit` | integer | 50 | Maximum number of batch operations to return |
| `status` | string | — | Filter by batch status, worked out from the batch's counts, which Telescope refreshes as its jobs run. Enum: `pending`, `processing`, `finished`, `failed`, `cancelled` |
| `name` | string | — | Filter by batch name (partial match) |
| `before` | integer | — | Only batches recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 batches at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching |

**When to use:** Monitoring batch job progress, investigating batch failures.

**Detail view (with `id`):** Shows batch name, progress percentage, total/pending/failed job counts, and failed job details with error messages and stack traces.

**Status indicators:** `[!]` failed, `[✓]` finished, `[→]` processing.

---

## cache

Lists and analyzes cache operations recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific cache operation |
| `request_id` | string | — | Filter cache operations by request ID (uses batch_id grouping) |
| `limit` | integer | 50 | Maximum number of cache operations to return |
| `operation` | string | — | Filter by operation type. Enum: `hit`, `miss`, `set`, `forget` |
| `key` | string | — | Filter by cache key (partial match) |
| `before` | integer | — | Only cache operations recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 cache operations at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching. Can't be combined with `request_id` |

**When to use:** Auditing cache hit/miss ratios, debugging cache invalidation, understanding cache usage per request.

**Detail view (with `id`):** Shows operation type, key, value (if available), expiration, and tags.

---

## commands

Lists and analyzes Artisan command executions recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific command execution |
| `limit` | integer | 50 | Maximum number of command executions to return |
| `command` | string | — | Filter by command name (partial match) |
| `status` | string | — | Filter by execution status, from the exit code. Enum: `success`, `error` |
| `before` | integer | — | Only command executions recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 command executions at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching |

**When to use:** Checking if scheduled commands ran, debugging command failures.

**Detail view (with `id`):** Shows command name, exit code, arguments, options, and output. Status derived from exit code: 0 = Success, null = Unknown, other = Error.

---

## dumps

Lists and analyzes dump entries (dd/dump calls) recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific dump entry |
| `limit` | integer | 50 | Maximum number of dump entries to return |

**When to use:** Finding dump/dd output in the application, locating debug statements.

**Detail view (with `id`):** Shows the full dump content. Telescope doesn't record the source file or line.

---

## events

Lists and analyzes application events recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific event |
| `request_id` | string | — | Filter events by request ID (uses batch_id grouping) |
| `limit` | integer | 50 | Maximum number of events to return |
| `name` | string | — | Filter by event name (partial match) |
| `before` | integer | — | Only events recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 events at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching. Can't be combined with `request_id` |

**When to use:** Understanding event flow, checking which listeners were triggered, debugging event-driven logic.

**Detail view (with `id`):** Shows event name, payload data, and list of listeners with count.

---

## gates

Lists and analyzes gate/authorization checks recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific gate check |
| `limit` | integer | 50 | Maximum number of gate checks to return |
| `ability` | string | — | Filter by gate ability name |
| `result` | string | — | Filter by check result: `allowed` or `denied` |
| `before` | integer | — | Only gate checks recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 gate checks at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching |

**When to use:** Debugging authorization issues, auditing access control decisions.

**Detail view (with `id`):** Shows ability name, result (Allowed/Denied), arguments, and context. Denied results marked with `[!]`.

---

## http-client

Lists and analyzes outgoing HTTP requests made by Laravel's HTTP client.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific HTTP client request |
| `limit` | integer | 50 | Maximum number of requests to return |
| `method` | string | — | Filter by HTTP method (GET, POST, etc.) |
| `status` | integer | — | Filter by HTTP status code |
| `url` | string | — | Filter by URL (partial match) |
| `before` | integer | — | Only requests recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 requests at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching |
| `since` | string | — | Only client requests recorded at or after this date (Carbon-parsable). Can't be combined with `id` |
| `until` | string | — | Only client requests recorded at or before this date (Carbon-parsable). Can't be combined with `id` |
| `mode` | string | full | `summary` returns counts by status code plus three recent examples instead of the full table and JSON |
| `user` | string | — | Only client requests made under this authenticated user ID (number, UUID or ULID; uses the `Auth:{id}` tag). Can't be combined with `id` |

**When to use:** Debugging third-party API calls, monitoring outgoing HTTP traffic, checking response times.

**Detail view (with `id`):** Shows method, URL, status, duration (seconds), request/response headers, and body.

**Note:** This tool tracks *outgoing* requests (via `Http::get()`, etc.), not *incoming* requests — use `requests` for those.

---

## jobs

Lists and analyzes queued job executions recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific job |
| `limit` | integer | 50 | Maximum number of jobs to return |
| `status` | string | — | Filter by status: `pending`, `processed`, `failed` |
| `queue` | string | — | Filter by specific queue name |
| `before` | integer | — | Only jobs recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 jobs at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching |

**When to use:** Monitoring job processing, debugging job failures, checking queue health.

**Detail view (with `id`):** Shows job class, queue, connection, attempts, data payload, and exception details (message + trace) if failed.

---

## mail

Lists and analyzes emails sent, recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific email |
| `limit` | integer | 50 | Maximum number of emails to return |
| `to` | string | — | Filter by recipient email address (to, cc or bcc, exact). On its own it reads `limit` emails at a time |
| `subject` | string | — | Filter by subject (partial match) |
| `before` | integer | — | Only emails recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. A `subject` search reads 100 emails at a time and a recipient-only search reads `limit`. When either reads a full window, the result gives the number to pass here to keep searching |
| `include_related` | boolean | true | Include summary of related entries |

**When to use:** Verifying emails were sent, debugging mail content, checking recipients.

**Detail view (with `id`):** Shows mailable class, subject, to/cc/bcc recipients (with names), HTML/text body, attachments, and related batch entries.

---

## models

Lists and analyzes Eloquent model operations recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific model operation |
| `request_id` | string | — | Filter by request ID (uses batch_id grouping) |
| `limit` | integer | 50 | Maximum number of operations to return |
| `action` | string | — | Filter by action type: `created`, `updated`, `deleted` |
| `model` | string | — | Filter by model class (partial match, e.g. `User` or `App\Models\User:1`) |
| `before` | integer | — | Only model operations recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 model operations at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching. Can't be combined with `request_id` |
| `include_related` | boolean | true | Include summary of related entries |

**When to use:** Tracking model changes, auditing data modifications, debugging unexpected writes.

**Detail view (with `id`):** Shows model class, action, key, old attributes, new attributes, changes diff, and related batch entries.

---

## notifications

Lists and analyzes notifications recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific notification |
| `limit` | integer | 50 | Maximum number of notifications to return |
| `channel` | string | — | Filter by channel (mail, database, slack, etc.) |
| `status` | string | — | Filter by status. Telescope records only sent notifications, so `sent` matches every one and `failed` matches none |
| `before` | integer | — | Only notifications recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 notifications at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching |
| `include_related` | boolean | true | Include summary of related entries |

**When to use:** Verifying notifications were delivered, debugging notification failures.

**Detail view (with `id`):** Shows notification class, channel, notifiable, response data, exception details (if failed, with first 5 trace frames), data payload, and related batch entries.

---

## prune

Prunes old Telescope entries from the database.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `hours` | integer | 24 | Number of hours to keep. Entries older than this will be permanently deleted |

**⚠️ DESTRUCTIVE OPERATION** — This tool permanently deletes Telescope entries. It cannot be undone.

**When to use:** Cleaning up old telemetry data to free database space. Equivalent to running `php artisan telescope:prune --hours={hours}`.

---

## redis

Lists and analyzes Redis command executions recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific Redis operation |
| `limit` | integer | 50 | Maximum number of operations to return |
| `command` | string | — | Filter by Redis command (e.g., GET, SET, DEL). Case-insensitive |
| `before` | integer | — | Only Redis operations recorded before this sequence number, the cursor Telescope's dashboard uses to load older entries. Filters read 100 Redis operations at a time; when a filtered search reads all 100, the result gives the number to pass here to keep searching |

**When to use:** Debugging Redis usage, monitoring command frequency, checking connection and duration.

**Detail view (with `id`):** Shows command name, parameters (truncated to 20 chars each), duration, connection, and result.

---

## stats

Aggregates Telescope entries into hourly or daily counts per entry type. Exact SQL GROUP BY over a `created_at` range (the range filter uses its index) — the trend analysis the dashboard does not offer.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `group_by` | string | hour | Bucket size. Enum: `hour`, `day` |
| `type` | string | — | Count only this entry type (e.g. `exception`, `request`, `query`). Omit for all types |
| `since` | string | −24 hours | Start of the window (Carbon-parsable; explicit offsets convert to the app timezone) |
| `until` | string | now | End of the window (Carbon-parsable; explicit offsets convert to the app timezone) |

**Output:** one row per bucket with total entries and a per-type breakdown, plus JSON with the same data. The window is shown in the application timezone (also `window.timezone` in JSON).

**Limits:** the window span is capped at 31 days for hourly buckets and 366 days for daily buckets. Windows starting or ending inside a daylight-saving fallback hour in the application timezone are rejected because stored timestamps are wall-clock strings; windows spanning the entire repeated hour are allowed (hourly output notes the combined bucket).

**Note:** counts only entries Telescope keeps on its index (`should_display_on_index`), the same filter the listings use. Repeated exception classes collapse into their latest occurrence, so older buckets can undercount them.

**When to use:** Rate checks after a deploy ("errors per hour since 15:00"), spotting spikes, and answering "how many X per hour/day" questions the other tools cannot answer.

---

## schedule

Lists and analyzes scheduled task executions recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific scheduled task |
| `limit` | integer | 50 | Maximum number of tasks to return |

**When to use:** Verifying scheduled tasks ran correctly, debugging scheduler issues.

**Detail view (with `id`):** Shows command/description, cron expression, status (Success/Running/Failed based on exit code), and output.

---

## views

Lists and analyzes Blade view renderings recorded by Telescope.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `id` | string | — | ID of specific view rendering |
| `request_id` | string | — | Filter views by request ID (uses batch_id grouping) |
| `limit` | integer | 50 | Maximum number of views to return |

**When to use:** Understanding which views are rendered per request, debugging view data.

**Detail view (with `id`):** Shows view name, file path, and data variables passed to the view.
