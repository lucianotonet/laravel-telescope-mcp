<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\BatchQuerySupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\PagingSupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\TimeRangeSupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\SummarySupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\UserTagSupport;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;
use LucianoTonet\TelescopeMcp\Support\ResultSummarizer;

/**
 * Tool for interacting with database queries recorded by Telescope
 */
class QueriesTool extends Tool
{
    use BatchQuerySupport;
    use PagingSupport;
    use TimeRangeSupport;
    use SummarySupport;
    use UserTagSupport;

    /** A SQL shape running this many times in one request is worth reporting as a likely N+1. */
    protected const REPEATED_QUERY_THRESHOLD = 5;

    /** The N+1 analysis reads every query of the request up to this cap. */
    protected const MAX_ANALYSIS_QUERIES = 1000;

    protected string $name = 'queries';
    protected string $title = 'Telescope Database Queries';
    protected string $description = 'Lists and analyzes database queries recorded by Telescope.';

    public function handle(Request $request, EntriesRepository $repository): Response
    {
        try {
            // Check for specific query details
            if ($id = $request->get('id')) {
                return $this->refuseTimeRangeWith($request, 'id')
                    ?? $this->refuseUserTagWith($request, 'id')
                    ?? $this->refuseRepeatedWith($request, 'id')
                    ?? $this->getQueryDetails($id, $repository);
            }

            // Check if filtering by path (most specific/direct UX)
            if ($path = $request->get('path')) {
                return $this->refuseBeforeWith($request, 'path')
                    ?? $this->refuseTimeRangeWith($request, 'path')
                    ?? $this->refuseUserTagWith($request, 'path')
                    ?? $this->refuseRepeatedWithSummary($request)
                    ?? $this->listQueriesForPath($path, $request, $repository);
            }

            // Check if filtering by request_id
            if ($requestId = $request->get('request_id')) {
                return $this->refuseBeforeWith($request, 'request_id')
                    ?? $this->refuseTimeRangeWith($request, 'request_id')
                    ?? $this->refuseUserTagWith($request, 'request_id')
                    ?? $this->refuseRepeatedWithSummary($request)
                    ?? $this->listQueriesForRequest($requestId, $request, $repository);
            }

            return $this->refuseRepeatedWithoutLookup($request)
                ?? $this->listQueries($request, $repository);
        } catch (\Exception $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    /**
     * The N+1 block only applies to request-scoped listings; refuse it
     * anywhere else, including an `id` lookup that arrives alongside
     * `request_id` or `path` (the `id` wins, so `repeated` would be ignored).
     */
    protected function refuseRepeatedWith(Request $request, string $parameter): ?Response
    {
        if (! $request->boolean('repeated', false)) {
            return null;
        }

        return Response::error("Error: repeated can't be combined with {$parameter}.");
    }

    /**
     * N+1 detection is scoped to one request, so a global call — reached when
     * `id`, `request_id` and `path` are all absent or falsy — has nothing to
     * group and fails loudly. (`handle()` routes on PHP truthiness, so a
     * `request_id` of `'0'` lands here too; an entry uuid of `'0'` does not
     * exist, so the guidance stays correct.)
     */
    protected function refuseRepeatedWithoutLookup(Request $request): ?Response
    {
        if (! $request->boolean('repeated', false)) {
            return null;
        }

        return Response::error('Error: repeated requires request_id or path, since N+1 patterns are scoped to a single request.');
    }

    /** The N+1 block is a detail view; refuse it inside a summary instead of ignoring the flag. */
    protected function refuseRepeatedWithSummary(Request $request): ?Response
    {
        if (! $request->boolean('repeated', false) || ! $this->summaryRequested($request)) {
            return null;
        }

        return Response::error("Error: repeated can't be combined with mode=summary — the N+1 block is a detail view. Drop mode=summary to see it.");
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('ID of specific DATABASE QUERY to view details (Caution: do not use a request ID here)'),
            'path' => $schema->string()->description('Get queries for the most recent request matching this path (e.g., /api/users)'),
            'request_id' => $schema->string()->description('Filter queries by a specific Request ID (ID returned by the requests tool)'),
            'limit' => $schema->integer()->default(50)->description('Maximum number of queries to return'),
            'mode' => $schema->string()->enum(['full', 'summary'])->default('full')->description('Use summary for counts by SQL shape plus a few recent examples instead of the full table and JSON'),
            'slow' => $schema->boolean()->default(false)->description('Filter only slow queries (>100ms), within up to 1,000 queries at a time (see before)'),
            'repeated' => $schema->boolean()->default(false)->description('Flag likely N+1 patterns: group the request queries by their prepared-statement fingerprint and report read statements that ran ' . self::REPEATED_QUERY_THRESHOLD . '+ times, regardless of the slow filter. Requires request_id or path; not with mode=summary'),
            'before' => $schema->integer()->description('Only queries recorded before this sequence number, the cursor Telescope\'s dashboard uses to load older entries. A slow search that may have more gives the number to pass here to keep searching. Can\'t be combined with path or request_id'),
            'since' => $schema->string()->description('Only queries recorded at or after this date (anything Carbon can parse, e.g. "2026-02-24 15:00:00" or "-24 hours"). Can\'t be combined with id, path or request_id'),
            'until' => $schema->string()->description('Only queries recorded at or before this date. Can\'t be combined with id, path or request_id'),
            'user' => $schema->string()->description('Only queries recorded under this authenticated user ID (a number, UUID or ULID; Telescope records an Auth:{id} tag on entries made while the default guard had a user). Can\'t be combined with id, path or request_id'),
        ];
    }

    protected function listQueries(Request $request, EntriesRepository $repository): Response
    {
        if ($refused = $this->refuseNegativeLimit($request)) {
            return $refused;
        }

        $limit = min($request->integer('limit', 50), 100);
        $slow = $request->boolean('slow', false);

        $filter = null;
        if ($slow) {
            $filter = function ($entry): bool {
                $content = is_array($entry->content) ? $entry->content : [];

                // Queries taking more than 100ms are considered slow
                return ($content['duration'] ?? $content['time'] ?? 0) > 100;
            };
        }

        // When looking for slow queries, widen the fetch window. Slow queries are
        // easily buried under many faster, more recent entries, so scanning only
        // the default (recent) page can miss them entirely.
        $window = min(1000, max($limit * 20, 500));

        [$since, $until] = $this->timeRange($request);
        $bounded = $since !== null || $until !== null;
        $userTag = $this->userTag($request);

        $read = $bounded
            ? $this->readEntriesInTimeRange($repository, EntryType::QUERY, $request, $limit, $filter, $since, $until, window: $window, tag: $userTag)
            : $this->readEntries($repository, EntryType::QUERY, $request, $limit, $filter, window: $window, tag: $userTag);
        if ($read['empty'] || ($userTag !== null && $read['read'] === 0)) {
            return Response::text($userTag === null ? 'No queries found.' : $this->emptyForUserMessage('queries', $userTag));
        }

        $queries = [];

        foreach (array_slice($read['matches'], 0, $limit) as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];
            $createdAt = DateFormatter::format($entry->createdAt ?? null);
            $duration = $content['duration'] ?? $content['time'] ?? 0;

            $queries[] = [
                'id' => $entry->id,
                'sql' => $content['sql'] ?? 'Unknown',
                'duration' => $duration,
                'connection' => $content['connection'] ?? 'default',
                'created_at' => $createdAt,
            ];
        }


        $userNote = $userTag !== null ? $this->userFilterNote($userTag) : '';

        if ($this->summaryRequested($request)) {
            return $this->summaryResponse(
                'Database Queries',
                $queries,
                'sql',
                'duration',
                $userTag !== null ? ['user_tag' => $userTag] : [],
                [ResultSummarizer::class, 'shape'],
                'created_at',
                ($bounded
                    ? $this->timeRangeNote($read, $limit, 'queries')
                    : $this->carryOnNote($read, $limit, 'queries')) . $userNote
            );
        }

        // Tabular formatting for readability
        $table = "Database Queries:\n\n";
        $table .= sprintf("%-5s %-50s %-10s %-15s %-20s\n", "ID", "SQL", "Time (ms)", "Connection", "Created At");
        $table .= str_repeat("-", 105) . "\n";

        foreach ($queries as $query) {
            // Truncate long SQL
            $sql = $this->safeString($query['sql']);
            if (strlen($sql) > 50) {
                $sql = substr($sql, 0, 47) . "...";
            }

            $table .= sprintf(
                "%-5s %-50s %-10s %-15s %-20s\n",
                $query['id'],
                $sql,
                number_format($query['duration'], 2),
                $query['connection'],
                $query['created_at']
            );
        }

        $table .= $bounded
            ? $this->timeRangeNote($read, $limit, 'queries')
            : $this->carryOnNote($read, $limit, 'queries');
        $table .= $userNote;

        $combinedText = $table . "\n\n--- JSON Data ---\n" . json_encode(array_filter([
            'total' => count($queries),
            'queries' => $queries,
            'user_tag' => $userTag,
        ], fn($value) => $value !== null), JSON_PRETTY_PRINT);

        return Response::text($combinedText);
    }

    protected function listQueriesForPath(string $path, Request $request, EntriesRepository $repository): Response
    {
        $requestId = $this->findRequestIdByPath($path);

        if (!$requestId) {
            return Response::error("No request found for path: {$path}");
        }

        return $this->listQueriesForRequest($requestId, $request, $repository);
    }

    protected function listQueriesForRequest(string $requestId, Request $request, EntriesRepository $repository): Response
    {
        // Get the batch_id for this request
        $batchId = $this->getBatchIdForRequest($requestId);

        if (!$batchId) {
            return Response::error("Request not found or has no batch ID: {$requestId}");
        }

        $limit = min($request->integer('limit', 50), 100);
        $slow = $request->boolean('slow', false);

        $repeated = [];
        $repeatedAnalysis = null;
        $analyzedEntries = null;

        if ($request->boolean('repeated', false)) {
            // One read serves both the display table (first `$limit` rows) and
            // the N+1 analysis (the whole batch, up to the cap) — the display
            // ordering is unchanged, both run ascending by sequence.
            $analyzedEntries = $this->getEntriesByBatchId($batchId, 'query', self::MAX_ANALYSIS_QUERIES);
            $entries = array_slice($analyzedEntries, 0, max(0, $limit));
            $repeated = $this->repeatedQueries($analyzedEntries);

            // Only when the read hit the cap is the exact total unknown;
            // otherwise the count of what was read is the total.
            $analyzedCount = count($analyzedEntries);
            $repeatedAnalysis = [
                'analyzed' => $analyzedCount,
                'total' => $analyzedCount === self::MAX_ANALYSIS_QUERIES
                    ? $this->countEntriesByBatchId($batchId, 'query')
                    : $analyzedCount,
            ];
        } else {
            // Get queries for this batch
            $entries = $this->getEntriesByBatchId($batchId, 'query', $limit);
        }

        // The display slice alone doesn't decide emptiness when repeated is on:
        // a `limit` of zero shows an empty table but must keep the analysis.
        if (empty($entries) && ($repeatedAnalysis === null || $analyzedEntries === [])) {
            return Response::text("No queries found for request: {$requestId}");
        }

        $queries = [];

        foreach ($entries as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];
            $createdAt = isset($entry->createdAt) ? DateFormatter::format($entry->createdAt) : 'Unknown';

            $duration = $content['duration'] ?? $content['time'] ?? 0;
            $isSlow = $duration > 100;

            // Skip if we're only looking for slow queries and this one isn't slow
            if ($slow && !$isSlow) {
                continue;
            }

            $queries[] = [
                'id' => $entry->id,
                'sql' => $content['sql'] ?? 'Unknown',
                'duration' => $duration,
                'connection' => $content['connection'] ?? 'default',
                'created_at' => $createdAt,
                'file' => $content['file'] ?? null,
                'line' => $content['line'] ?? null,
            ];
        }

        if ($this->summaryRequested($request)) {
            return $this->summaryResponse('Queries for Request', $queries, 'sql', 'duration', [
                'request_id' => $requestId,
                'batch_id' => $batchId,
            ], [ResultSummarizer::class, 'shape']);
        }

        // Tabular formatting with request context
        $table = "Queries for Request: {$requestId}\n";
        $table .= "Batch ID: {$batchId}\n";
        $table .= "Total: " . count($queries) . " queries\n\n";
        $table .= sprintf("%-5s %-50s %-10s %-15s %-20s\n", "ID", "SQL", "Time (ms)", "Connection", "Created At");
        $table .= str_repeat("-", 105) . "\n";

        foreach ($queries as $query) {
            $sql = $this->safeString($query['sql']);
            if (strlen($sql) > 50) {
                $sql = substr($sql, 0, 47) . "...";
            }

            $table .= sprintf(
                "%-5s %-50s %-10s %-15s %-20s\n",
                $query['id'],
                $sql,
                number_format($query['duration'], 2),
                $query['connection'],
                $query['created_at']
            );
        }

        if ($repeated !== []) {
            $table .= "\nLikely N+1 patterns (same prepared SQL running " . self::REPEATED_QUERY_THRESHOLD
                . "+ times in this request, read statements only):\n";
            foreach ($repeated as $info) {
                $location = $info['location'] !== null && $info['location'] !== ':' ? " (first at {$info['location']})" : '';
                $table .= sprintf(
                    "- %-60s %d runs, %s ms total%s\n",
                    ResultSummarizer::short($info['sql'], 60),
                    $info['count'],
                    number_format($info['total'], 2),
                    $location
                );
            }
        }

        if ($repeatedAnalysis !== null) {
            $analyzed = $repeatedAnalysis['analyzed'];
            $total = $repeatedAnalysis['total'];
            $table .= $analyzed < $total
                ? "\nN+1 analysis covered {$analyzed} of {$total} queries in this request (cap of " . self::MAX_ANALYSIS_QUERIES . ").\n"
                : "\nN+1 analysis covered all {$analyzed} queries in this request.\n";
        }

        $combinedText = $table . "\n\n--- JSON Data ---\n" . json_encode(array_filter([
            'request_id' => $requestId,
            'batch_id' => $batchId,
            'total' => count($queries),
            'queries' => $queries,
            'repeated' => $repeated === [] ? null : $repeated,
            'repeated_analysis' => $repeatedAnalysis,
        ], fn($value) => $value !== null), JSON_PRETTY_PRINT);

        return Response::text($combinedText);
    }

    /**
     * Group one request's queries by their prepared-statement fingerprint and
     * keep the shapes that ran at least REPEATED_QUERY_THRESHOLD times — the
     * classic N+1 signature.
     *
     * The stored `sql` has bindings already replaced (QueryWatcher's
     * replaceBindings), so "select * from users where id = 1|2|3" would never
     * group by text; `hash` is md5 of the prepared SQL with the placeholders
     * intact — exactly the "same statement, different values" fingerprint.
     * Only read statements are flagged: several identical INSERTs in one
     * request are a bulk write, not an N+1. CTE-wrapped statements
     * (`WITH ... SELECT`) and parenthesized unions are skipped conservatively —
     * in Postgres a CTE can wrap DML, so `select|show` stays the safe filter.
     * Leading SQL comments (block comments and `--` line comments) are
     * skipped before the keyword check — QueryWatcher preserves them — while
     * the original SQL is still reported and the recorded `hash` still drives
     * grouping.
     *
     * @param  array<int, object>  $entries
     * @return array<string, array{count: int, total: float, sql: string, location: string|null}>
     */
    protected function repeatedQueries(array $entries, int $threshold = self::REPEATED_QUERY_THRESHOLD): array
    {
        $groups = [];

        foreach ($entries as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];
            $sql = (string) ($content['sql'] ?? '');

            if (! $this->isReadStatement($sql)) {
                continue;
            }

            // An empty `hash` would collapse unrelated queries into one
            // bucket; fall back to md5 of the stored SQL instead.
            $hash = $content['hash'] ?? null;
            $key = (is_string($hash) && $hash !== '') ? $hash : md5($sql);

            $file = $content['file'] ?? null;
            $line = $content['line'] ?? null;

            if (! isset($groups[$key])) {
                $groups[$key] = ['count' => 0, 'total' => 0, 'sql' => $sql, 'location' => null];
            }

            $groups[$key]['count']++;
            $groups[$key]['total'] = round($groups[$key]['total'] + ($content['duration'] ?? $content['time'] ?? 0), 2);
            $groups[$key]['location'] ??= ($file === null || $file === '') ? null : ($file . ($line !== null ? ':' . $line : ''));
        }

        uasort($groups, function (array $a, array $b): int {
            return $b['count'] <=> $a['count'] ?: $b['total'] <=> $a['total'];
        });

        return array_filter($groups, fn(array $info) => $info['count'] >= $threshold);
    }

    /**
     * Whether the stored SQL runs a read statement, skipping any leading
     * whitespace and SQL comments. Comments stay verbatim in the stored SQL
     * and in `hash`, so only the keyword check needs to look past them.
     */
    protected function isReadStatement(string $sql): bool
    {
        $length = strlen($sql);
        $position = 0;

        while ($position < $length) {
            $position += strspn($sql, " \t\n\r\f\v", $position);

            if (substr($sql, $position, 2) === '/*') {
                // Support nested block comments (PostgreSQL); an unterminated
                // comment leaves no statement to classify.
                $depth = 1;
                $position += 2;

                while ($position < $length && $depth > 0) {
                    if (substr($sql, $position, 2) === '/*') {
                        $depth++;
                        $position += 2;
                    } elseif (substr($sql, $position, 2) === '*/') {
                        $depth--;
                        $position += 2;
                    } else {
                        $position++;
                    }
                }

                if ($depth > 0) {
                    return false;
                }

                continue;
            }

            if (substr($sql, $position, 2) === '--' || $sql[$position] === '#') {
                $newline = strpos($sql, "\n", $position);
                if ($newline === false) {
                    return false;
                }
                $position = $newline + 1;
                continue;
            }

            break;
        }

        return (bool) preg_match('/\A(select|show)\b/i', substr($sql, $position));
    }

    protected function getQueryDetails(string $id, EntriesRepository $repository): Response
    {
        $entry = $repository->find($id);

        if (!$entry) {
            // Smart Fallback: if not found, check if it's a request ID
            $batchId = $this->getBatchIdForRequest($id);
            if ($batchId) {
                return $this->listQueriesForRequest($id, new Request(['limit' => 50]), $repository);
            }
            return Response::error("Query not found: {$id}");
        }

        if ($entry->type !== EntryType::QUERY) {
            // If ID belongs to another type (like request), and it has a batch, show its queries
            $batchId = $this->getBatchIdForRequest($id);
            if ($batchId) {
                return $this->listQueriesForRequest($id, new Request(['limit' => 50]), $repository);
            }
        }

        $content = is_array($entry->content) ? $entry->content : [];
        $createdAt = DateFormatter::format($entry->createdAt ?? null);
        $duration = $content['duration'] ?? $content['time'] ?? 0;

        // Detailed formatting of the query
        $output = "Database Query Details:\n\n";
        $output .= "ID: {$entry->id}\n";
        $output .= "Connection: " . ($content['connection'] ?? 'default') . "\n";
        $output .= "Duration: " . number_format($duration, 2) . "ms\n";
        $output .= "Created At: {$createdAt}\n\n";

        // Location if available
        if (isset($content['file'])) {
            $output .= "Source: {$content['file']} at line {$content['line']}\n\n";
        }

        // Full SQL
        $output .= "SQL:\n" . ($content['sql'] ?? 'Unknown') . "\n\n";

        // Bindings if available
        if (isset($content['bindings']) && !empty($content['bindings'])) {
            $output .= "Bindings:\n" . json_encode($content['bindings'], JSON_PRETTY_PRINT) . "\n";
        }

        // Backtrace if available
        if (isset($content['backtrace']) && !empty($content['backtrace'])) {
            $output .= "Backtrace:\n";
            foreach (array_slice($content['backtrace'], 0, 5) as $frame) {
                $file = $frame['file'] ?? 'unknown';
                $line = $frame['line'] ?? '?';
                $output .= "- {$file}:{$line}\n";
            }
        }

        $combinedText = $output . "\n\n--- JSON Data ---\n" . json_encode([
            'id' => $entry->id,
            'connection' => $content['connection'] ?? 'default',
            'duration' => $duration,
            'created_at' => $createdAt,
            'location' => [
                'file' => $content['file'] ?? null,
                'line' => $content['line'] ?? null,
            ],
            'sql' => $content['sql'] ?? 'Unknown',
            'bindings' => $content['bindings'] ?? [],
            'backtrace' => $content['backtrace'] ?? [],
        ], JSON_PRETTY_PRINT);

        return Response::text($combinedText);
    }

    /**
     * Safely convert a value to string
     */
    protected function safeString($value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (string) $value;
        }
        if (is_array($value) || is_object($value)) {
            return json_encode($value);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_null($value)) {
            return 'null';
        }
        return (string) $value;
    }
}
