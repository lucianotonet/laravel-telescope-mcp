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

/**
 * Tool for interacting with HTTP requests recorded by Telescope
 */
class RequestsTool extends Tool
{
    use BatchQuerySupport;
    use PagingSupport;
    use TimeRangeSupport;
    use SummarySupport;
    use UserTagSupport;

    protected string $name = 'requests';
    protected string $title = 'Telescope Requests';
    protected string $description = 'Lists and analyzes HTTP requests recorded by Telescope.';

    public function handle(Request $request, EntriesRepository $repository): Response
    {
        try {
            if ($id = $request->get('id')) {
                if ($refused = $this->refuseTimeRangeWith($request, 'id')) {
                    return $refused;
                }
                if ($refused = $this->refuseUserTagWith($request, 'id')) {
                    return $refused;
                }

                $includeRelated = $request->boolean('include_related', true);
                $includeQueries = $request->boolean('include_queries', false);
                return $this->getRequestDetails($id, $includeRelated, $includeQueries, $repository);
            }
            return $this->listRequests($request, $repository);
        } catch (\Exception $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('ID of specific request'),
            'limit' => $schema->integer()->default(50)->description('Max requests'),
            'mode' => $schema->string()->enum(['full', 'summary'])->default('full')->description('Use summary for counts by status code plus a few recent examples instead of the full table and JSON'),
            'method' => $schema->string()->description('Filter by HTTP method, within 100 requests at a time (see before)'),
            'status' => $schema->integer()->description('Filter by status code, within 100 requests at a time (see before)'),
            'path' => $schema->string()->description('Filter by path, within 100 requests at a time (see before)'),
            'before' => $schema->integer()->description('Only requests recorded before this sequence number, the cursor Telescope\'s dashboard uses to load older entries. A filtered search that reads 100 requests gives the number to pass here to keep searching'),
            'since' => $schema->string()->description('Only requests recorded at or after this date (anything Carbon can parse, e.g. "2026-02-24 15:00:00" or "-24 hours"). Can\'t be combined with id'),
            'until' => $schema->string()->description('Only requests recorded at or before this date. Can\'t be combined with id'),
            'user' => $schema->string()->description('Only requests made by this authenticated user ID (a number, UUID or ULID; Telescope records an Auth:{id} tag on entries made while the default guard had a user). Can\'t be combined with id'),
            'include_related' => $schema->boolean()->default(true)->description('Include summary of related entries'),
            'include_queries' => $schema->boolean()->default(false)->description('Include detailed queries associated with this request'),
        ];
    }

    protected function listRequests(Request $request, EntriesRepository $repository): Response
    {
        if ($refused = $this->refuseNegativeLimit($request)) {
            return $refused;
        }

        $limit = min($request->integer('limit', 50), 100);
        $methodFilter = $request->get('method');
        $statusFilter = $request->get('status');
        $pathFilter = $request->get('path');

        $filter = null;
        if ($methodFilter !== null || $statusFilter !== null || $pathFilter !== null) {
            $filter = function ($entry) use ($methodFilter, $statusFilter, $pathFilter): bool {
                $content = is_array($entry->content) ? $entry->content : [];
                $uri = (string) ($content['uri'] ?? 'Unknown');
                $parsedPath = parse_url($uri, PHP_URL_PATH);
                $uriPath = ($parsedPath === false || $parsedPath === null) ? $uri : $parsedPath;

                if ($methodFilter !== null && strtoupper((string) $methodFilter) !== strtoupper((string) ($content['method'] ?? 'Unknown'))) {
                    return false;
                }

                if ($statusFilter !== null && (int) $statusFilter !== (int) ($content['response_status'] ?? 0)) {
                    return false;
                }

                return $pathFilter === null || '/' . ltrim((string) $pathFilter, '/') === '/' . ltrim($uriPath, '/');
            };
        }

        [$since, $until] = $this->timeRange($request);
        $bounded = $since !== null || $until !== null;
        $userTag = $this->userTag($request);

        $read = $bounded
            ? $this->readEntriesInTimeRange($repository, EntryType::REQUEST, $request, $limit, $filter, $since, $until, tag: $userTag)
            : $this->readEntries($repository, EntryType::REQUEST, $request, $limit, $filter, tag: $userTag);
        if ($read['empty'] || ($userTag !== null && $read['read'] === 0)) {
            return Response::text($userTag === null ? 'No requests found.' : $this->emptyForUserMessage('requests', $userTag));
        }

        $requests = [];
        foreach (array_slice($read['matches'], 0, $limit) as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];

            $requests[] = [
                'id' => $entry->id,
                'method' => (string) ($content['method'] ?? 'Unknown'),
                'uri' => (string) ($content['uri'] ?? 'Unknown'),
                'status' => (int) ($content['response_status'] ?? 0),
                'duration' => $content['duration'] ?? 0,
                'created_at' => DateFormatter::format($entry->createdAt ?? null),
            ];
        }

        $userNote = $userTag !== null ? $this->userFilterNote($userTag) : '';

        if ($this->summaryRequested($request)) {
            return $this->summaryResponse(
                'HTTP Requests',
                $requests,
                'status',
                'uri',
                $userTag !== null ? ['user_tag' => $userTag] : [],
                null,
                'created_at',
                ($bounded
                    ? $this->timeRangeNote($read, $limit, 'requests')
                    : $this->carryOnNote($read, $limit, 'requests')) . $userNote
            );
        }

        $table = "HTTP Requests:\n\n";
        $table .= sprintf("%-5s %-7s %-50s %-7s %-10s %-20s\n", "ID", "Method", "URI", "Status", "Time (ms)", "Created At");
        $table .= str_repeat("-", 120) . "\n";

        foreach ($requests as $req) {
            $uri = strlen($req['uri']) > 50 ? substr($req['uri'], 0, 47) . "..." : $req['uri'];
            $statusStr = sprintf("%d", $req['status']);
            if ($req['status'] >= 500) {
                $statusStr .= " [E]";
            } elseif ($req['status'] >= 400) {
                $statusStr .= " [W]";
            }

            $table .= sprintf(
                "%-5s %-7s %-50s %-7s %-10s %-20s\n",
                $req['id'],
                $req['method'],
                $uri,
                $statusStr,
                number_format($req['duration'], 2),
                $req['created_at']
            );
        }

        $table .= $bounded
            ? $this->timeRangeNote($read, $limit, 'requests')
            : $this->carryOnNote($read, $limit, 'requests');
        $table .= $userNote;
        $table .= "\n\n--- JSON Data ---\n" . json_encode(array_filter([
            'total' => count($requests),
            'requests' => $requests,
            'user_tag' => $userTag,
        ], fn($value) => $value !== null), JSON_PRETTY_PRINT);
        return Response::text($table);
    }

    protected function getRequestDetails(string $id, bool $includeRelated, bool $includeQueries, EntriesRepository $repository): Response
    {
        $entry = $repository->find($id);
        if (!$entry) {
            return Response::error("Request not found: {$id}");
        }

        $content = is_array($entry->content) ? $entry->content : [];
        $createdAt = DateFormatter::format($entry->createdAt ?? null);

        $output = "HTTP Request Details:\n\n";
        $output .= "ID: {$entry->id}\nMethod: " . ($content['method'] ?? 'Unknown') . "\n";
        $output .= "URI: " . ($content['uri'] ?? 'Unknown') . "\n";
        $output .= "Status: " . ($content['response_status'] ?? 'Unknown') . "\n";
        $output .= "Duration: " . number_format(($content['duration'] ?? 0), 2) . " ms\n";
        $output .= "Created At: {$createdAt}\n";

        $relatedSummary = [];
        $batchQueries = [];

        if (($includeRelated || $includeQueries) && isset($entry->batchId) && $entry->batchId) {
            if ($includeRelated) {
                $summary = $this->getBatchSummary($entry->batchId);
                $typeLabels = [
                    'query' => 'Queries',
                    'log' => 'Logs',
                    'cache' => 'Cache Operations',
                    'model' => 'Model Events',
                    'view' => 'Views',
                    'exception' => 'Exceptions',
                    'event' => 'Events',
                    'job' => 'Jobs',
                    'mail' => 'Mails',
                    'notification' => 'Notifications',
                    'redis' => 'Redis Operations',
                ];

                $output .= "\n--- Related Entries ---\n";
                $hasRelated = false;
                foreach ($summary as $type => $count) {
                    if ($type !== 'request') {
                        $label = $typeLabels[$type] ?? ucfirst($type);
                        $output .= "- {$label}: {$count}\n";
                        $relatedSummary[$type] = $count;
                        $hasRelated = true;
                    }
                }
                if ($hasRelated) {
                    $output .= "\nTip: Use 'queries --request_id={$id}' to see queries for this request.\n";
                } else {
                    $output .= "(No related entries found)\n";
                }
            }

            if ($includeQueries) {
                $queryEntries = $this->getEntriesByBatchId($entry->batchId, 'query', 10);
                if (!empty($queryEntries)) {
                    $output .= "\n--- Associated Queries (Top 10) ---\n";
                    foreach ($queryEntries as $q) {
                        $sql = $q->content['sql'] ?? 'Unknown';
                        $time = $q->content['time'] ?? 0;
                        $location = isset($q->content['file']) ? " ({$q->content['file']}:{$q->content['line']})" : "";

                        $output .= sprintf(
                            "[%s] %-50s (%s ms)%s\n",
                            $q->id,
                            strlen($sql) > 50 ? substr($sql, 0, 47) . '...' : $sql,
                            number_format($time, 2),
                            $location
                        );

                        $batchQueries[] = [
                            'id' => $q->id,
                            'sql' => $sql,
                            'duration' => $time,
                            'location' => [
                                'file' => $q->content['file'] ?? null,
                                'line' => $q->content['line'] ?? null,
                            ],
                        ];
                    }
                }
            }
        }

        $output .= "\n";
        if (!empty($content['headers'])) {
            $output .= "Request Headers:\n";
            foreach ($content['headers'] as $name => $values) {
                $output .= "- {$name}: " . implode(", ", (array) $values) . "\n";
            }
            $output .= "\n";
        }

        if (!empty($content['payload'])) {
            $output .= "Request Payload:\n" . json_encode($content['payload'], JSON_PRETTY_PRINT) . "\n\n";
        }

        if (!empty($content['response_headers'])) {
            $output .= "Response Headers:\n";
            foreach ($content['response_headers'] as $name => $values) {
                $output .= "- {$name}: " . implode(", ", (array) $values) . "\n";
            }
            $output .= "\n";
        }

        // Telescope keeps a JSON body (or a view's name and data) as an array, and
        // anything else as a string: plain text, or a description such as
        // "HTML Response", "Redirected to ...", "Empty Response" or "Purged By Telescope".
        if (isset($content['response'])) {
            $body = is_string($content['response']) ? $content['response'] : json_encode($content['response'], JSON_PRETTY_PRINT);
            $output .= "Response Body:\n" . $body . "\n\n";
        }

        $jsonData = [
            'id' => $entry->id,
            'batch_id' => $entry->batchId ?? null,
            'method' => $content['method'] ?? 'Unknown',
            'uri' => $content['uri'] ?? 'Unknown',
            'status' => $content['response_status'] ?? 'Unknown',
            'duration' => $content['duration'] ?? 0,
            'created_at' => $createdAt,
        ];
        if (!empty($relatedSummary)) {
            $jsonData['related_entries'] = $relatedSummary;
        }

        if (!empty($batchQueries)) {
            $jsonData['queries'] = $batchQueries;
        }

        $output .= "\n\n--- JSON Data ---\n" . json_encode($jsonData, JSON_PRETTY_PRINT);
        return Response::text($output);
    }
}
