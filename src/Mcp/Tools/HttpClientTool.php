<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\PagingSupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\TimeRangeSupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\SummarySupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\UserTagSupport;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;

/**
 * Tool for interacting with HTTP client requests recorded by Telescope
 */
class HttpClientTool extends Tool
{
    use PagingSupport;
    use TimeRangeSupport;
    use SummarySupport;
    use UserTagSupport;

    protected string $name = 'http-client';
    protected string $title = 'Telescope HTTP Client';
    protected string $description = 'Lists and analyzes HTTP requests made by Laravel HTTP client.';

    public function handle(Request $request, EntriesRepository $repository): Response
    {
        try {
            if ($id = $request->get('id')) {
                return $this->refuseTimeRangeWith($request, 'id')
                    ?? $this->refuseUserTagWith($request, 'id')
                    ?? $this->getRequestDetails($id, $repository);
            }
            return $this->listRequests($request, $repository);
        } catch (\Exception $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('ID of specific HTTP client request'),
            'limit' => $schema->integer()->default(50)->description('Max requests'),
            'mode' => $schema->string()->enum(['full', 'summary'])->default('full')->description('Use summary for counts by status code plus a few recent examples instead of the full table and JSON'),
            'method' => $schema->string()->description('Filter by HTTP method (GET, POST, etc), within 100 requests at a time (see before)'),
            'status' => $schema->integer()->description('Filter by HTTP status code, within 100 requests at a time (see before)'),
            'url' => $schema->string()->description('Filter by URL (partial match), within 100 requests at a time (see before)'),
            'before' => $schema->integer()->description('Only requests recorded before this sequence number, the cursor Telescope\'s dashboard uses to load older entries. A filtered search that reads 100 requests gives the number to pass here to keep searching'),
            'since' => $schema->string()->description('Only client requests recorded at or after this date (anything Carbon can parse, e.g. "2026-02-24 15:00:00" or "-24 hours"). Can\'t be combined with id'),
            'until' => $schema->string()->description('Only client requests recorded at or before this date. Can\'t be combined with id'),
            'user' => $schema->string()->description('Only client requests made under this authenticated user ID (a number, UUID or ULID; Telescope records an Auth:{id} tag on entries made while the default guard had a user). Can\'t be combined with id'),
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
        $urlFilter = $request->get('url');

        $filter = null;
        if ($methodFilter !== null || $statusFilter !== null || $urlFilter !== null) {
            // Telescope tags client requests with the host only, so filter on the entry content instead.
            $filter = function ($entry) use ($methodFilter, $statusFilter, $urlFilter): bool {
                $content = is_array($entry->content) ? $entry->content : [];

                if ($methodFilter !== null && strtoupper((string) $methodFilter) !== strtoupper((string) ($content['method'] ?? ''))) {
                    return false;
                }

                if ($statusFilter !== null && (int) $statusFilter !== (int) ($content['response_status'] ?? 0)) {
                    return false;
                }

                return $urlFilter === null || stripos((string) ($content['uri'] ?? ''), (string) $urlFilter) !== false;
            };
        }

        [$since, $until] = $this->timeRange($request);
        $bounded = $since !== null || $until !== null;
        $userTag = $this->userTag($request);

        $read = $bounded
            ? $this->readEntriesInTimeRange($repository, EntryType::CLIENT_REQUEST, $request, $limit, $filter, $since, $until, tag: $userTag)
            : $this->readEntries($repository, EntryType::CLIENT_REQUEST, $request, $limit, $filter, tag: $userTag);
        if ($read['empty'] || ($userTag !== null && $read['read'] === 0)) {
            return Response::text($userTag === null ? 'No HTTP client requests found.' : $this->emptyForUserMessage('HTTP client requests', $userTag));
        }

        $requests = [];
        foreach (array_slice($read['matches'], 0, $limit) as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];

            $requests[] = [
                'id' => $entry->id,
                'method' => $content['method'] ?? 'Unknown',
                'url' => $content['uri'] ?? 'Unknown',
                'status' => $content['response_status'] ?? 0,
                'duration' => isset($content['duration']) ? round($content['duration'] / 1000, 2) : 0,
                'created_at' => DateFormatter::format($entry->createdAt),
            ];
        }

        $userNote = $userTag !== null ? $this->userFilterNote($userTag) : '';

        if ($this->summaryRequested($request)) {
            return $this->summaryResponse(
                'HTTP Client Requests',
                $requests,
                'status',
                'url',
                $userTag !== null ? ['user_tag' => $userTag] : [],
                null,
                'created_at',
                ($bounded
                    ? $this->timeRangeNote($read, $limit, 'requests')
                    : $this->carryOnNote($read, $limit, 'requests')) . $userNote
            );
        }

        $table = "HTTP Client Requests:\n\n";
        $table .= sprintf("%-5s %-6s %-50s %-7s %-8s %-20s\n", "ID", "Method", "URL", "Status", "Time(s)", "Created At");
        $table .= str_repeat("-", 100) . "\n";

        foreach ($requests as $req) {
            $url = strlen($req['url']) > 50 ? substr($req['url'], 0, 47) . "..." : $req['url'];
            $table .= sprintf(
                "%-5s %-6s %-50s %-7s %-8s %-20s\n",
                $req['id'],
                $req['method'],
                $url,
                $req['status'],
                $req['duration'],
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

    protected function getRequestDetails(string $id, EntriesRepository $repository): Response
    {
        $entry = $repository->find($id);
        if (!$entry) {
            return Response::error("HTTP client request not found: {$id}");
        }

        $content = is_array($entry->content) ? $entry->content : [];
        $createdAt = DateFormatter::format($entry->createdAt);

        $output = "HTTP Client Request Details:\n\n";
        $output .= "ID: {$entry->id}\n";
        $output .= "Method: " . ($content['method'] ?? 'Unknown') . "\n";
        $output .= "URL: " . ($content['uri'] ?? 'Unknown') . "\n";
        $output .= "Status: " . ($content['response_status'] ?? 0) . "\n";
        $output .= "Duration: " . (isset($content['duration']) ? round($content['duration'] / 1000, 2) . "s" : 'Unknown') . "\n";
        $output .= "Created At: {$createdAt}\n\n";

        if (isset($content['headers']) && !empty($content['headers'])) {
            $output .= "Request Headers:\n";
            foreach ($content['headers'] as $name => $values) {
                $output .= "- {$name}: " . implode(', ', (array) $values) . "\n";
            }
            $output .= "\n";
        }

        if (isset($content['payload']) && !empty($content['payload'])) {
            $output .= "Request Body:\n" . json_encode($content['payload'], JSON_PRETTY_PRINT) . "\n\n";
        }

        if (isset($content['response_headers']) && !empty($content['response_headers'])) {
            $output .= "Response Headers:\n";
            foreach ($content['response_headers'] as $name => $values) {
                $output .= "- {$name}: " . implode(', ', (array) $values) . "\n";
            }
            $output .= "\n";
        }

        // Telescope keeps a JSON body as an array, and anything else as a string:
        // plain text, or a description such as "HTML Response", "Redirected to ...",
        // "Empty Response" or "Purged By Telescope".
        if (isset($content['response'])) {
            $body = is_string($content['response']) ? $content['response'] : json_encode($content['response'], JSON_PRETTY_PRINT);
            $output .= "Response Body:\n" . $body . "\n";
        }

        $jsonData = [
            'id' => $entry->id,
            'method' => $content['method'] ?? 'Unknown',
            'url' => $content['uri'] ?? 'Unknown',
            'status' => $content['response_status'] ?? 0,
            'duration' => isset($content['duration']) ? round($content['duration'] / 1000, 2) : 0,
            'created_at' => $createdAt,
        ];

        $output .= "\n\n--- JSON Data ---\n" . json_encode($jsonData, JSON_PRETTY_PRINT);
        return Response::text($output);
    }
}
