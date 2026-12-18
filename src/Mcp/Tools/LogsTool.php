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
 * Tool for interacting with log entries recorded by Telescope
 */
class LogsTool extends Tool
{
    use BatchQuerySupport;
    use PagingSupport;
    use TimeRangeSupport;
    use SummarySupport;
    use UserTagSupport;

    protected string $name = 'logs';
    protected string $title = 'Telescope Logs';
    protected string $description = 'Lists and analyzes log entries recorded by Telescope.';

    public function handle(Request $request, EntriesRepository $repository): Response
    {
        try {
            if ($id = $request->get('id')) {
                return $this->refuseTimeRangeWith($request, 'id')
                    ?? $this->refuseUserTagWith($request, 'id')
                    ?? $this->getLogDetails($id, $repository);
            }

            if ($requestId = $request->get('request_id')) {
                return $this->refuseBeforeWith($request, 'request_id')
                    ?? $this->refuseTimeRangeWith($request, 'request_id')
                    ?? $this->refuseUserTagWith($request, 'request_id')
                    ?? $this->listLogsForRequest($requestId, $request, $repository);
            }

            return $this->listLogs($request, $repository);
        } catch (\Exception $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('ID of the specific log entry to view details'),
            'request_id' => $schema->string()->description('Filter logs by the request ID they belong to (uses batch_id grouping)'),
            'limit' => $schema->integer()->default(50)->description('Maximum number of log entries to return'),
            'mode' => $schema->string()->enum(['full', 'summary'])->default('full')->description('Use summary for counts by log level plus a few recent examples instead of the full table and JSON'),
            'level' => $schema->string()->enum(['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'])
                ->description('Filter by log level, within 100 log entries at a time (see before)'),
            'message' => $schema->string()->description('Filter by log message content, within 100 log entries at a time (see before)'),
            'before' => $schema->integer()->description('Only log entries recorded before this sequence number, the cursor Telescope\'s dashboard uses to load older entries. A filtered search that reads 100 log entries gives the number to pass here to keep searching. Can\'t be combined with request_id'),
            'since' => $schema->string()->description('Only logs recorded at or after this date (anything Carbon can parse, e.g. "2026-02-24 15:00:00" or "-24 hours"). Can\'t be combined with id or request_id'),
            'until' => $schema->string()->description('Only logs recorded at or before this date. Can\'t be combined with id or request_id'),
            'user' => $schema->string()->description('Only logs recorded under this authenticated user ID (a number, UUID or ULID; Telescope records an Auth:{id} tag on entries made while the default guard had a user). Can\'t be combined with id or request_id'),
        ];
    }

    protected function listLogs(Request $request, EntriesRepository $repository): Response
    {
        if ($refused = $this->refuseNegativeLimit($request)) {
            return $refused;
        }

        $limit = min($request->integer('limit', 50), 100);
        $levelFilter = $request->get('level');
        $messageFilter = $request->get('message');

        // Note: Telescope doesn't tag logs by default, so we read entries and filter manually
        $filter = null;
        if ($levelFilter || $messageFilter) {
            $filter = function ($entry) use ($levelFilter, $messageFilter): bool {
                $content = is_array($entry->content) ? $entry->content : [];

                // Filter by level if specified
                if ($levelFilter && strtolower((string) ($content['level'] ?? 'Unknown')) !== strtolower($levelFilter)) {
                    return false;
                }

                // Filter by message content if specified (case-insensitive partial match)
                return ! $messageFilter || stripos((string) ($content['message'] ?? 'No message'), $messageFilter) !== false;
            };
        }

        [$since, $until] = $this->timeRange($request);
        $bounded = $since !== null || $until !== null;
        $userTag = $this->userTag($request);

        $read = $bounded
            ? $this->readEntriesInTimeRange($repository, EntryType::LOG, $request, $limit, $filter, $since, $until, tag: $userTag)
            : $this->readEntries($repository, EntryType::LOG, $request, $limit, $filter, tag: $userTag);
        if ($read['empty'] || ($userTag !== null && $read['read'] === 0)) {
            return Response::text($userTag === null ? 'No log entries found.' : $this->emptyForUserMessage('log entries', $userTag));
        }

        $logs = [];
        foreach (array_slice($read['matches'], 0, $limit) as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];
            $level = $content['level'] ?? 'Unknown';
            $message = $content['message'] ?? 'No message';

            $createdAt = DateFormatter::format($entry->createdAt);

            $logs[] = [
                'id' => $entry->id,
                'level' => $level,
                'message' => $message,
                'created_at' => $createdAt,
            ];
        }

        $userNote = $userTag !== null ? $this->userFilterNote($userTag) : '';

        if ($this->summaryRequested($request)) {
            return $this->summaryResponse(
                'Log Entries',
                $logs,
                'level',
                'message',
                $userTag !== null ? ['user_tag' => $userTag] : [],
                null,
                'created_at',
                ($bounded
                    ? $this->timeRangeNote($read, $limit, 'log entries')
                    : $this->carryOnNote($read, $limit, 'log entries')) . $userNote
            );
        }

        $table = "Log Entries:\n\n";
        $table .= sprintf("%-5s %-10s %-60s %-20s\n", "ID", "Level", "Message", "Created At");
        $table .= str_repeat("-", 100) . "\n";

        foreach ($logs as $log) {
            $message = $this->safeString($log['message']);
            if (strlen($message) > 60) {
                $message = substr($message, 0, 57) . "...";
            }

            $table .= sprintf(
                "%-5s %-10s %-60s %-20s\n",
                $log['id'],
                strtoupper($log['level']),
                $message,
                $log['created_at']
            );
        }

        $table .= $bounded
            ? $this->timeRangeNote($read, $limit, 'log entries')
            : $this->carryOnNote($read, $limit, 'log entries');
        $table .= $userNote;
        $table .= "\n\n--- JSON Data ---\n" . json_encode(array_filter([
            'total' => count($logs),
            'logs' => $logs,
            'user_tag' => $userTag,
        ], fn($value) => $value !== null), JSON_PRETTY_PRINT);

        return Response::text($table);
    }

    protected function listLogsForRequest(string $requestId, Request $request, EntriesRepository $repository): Response
    {
        $batchId = $this->getBatchIdForRequest($requestId);

        if (!$batchId) {
            return Response::error("Request not found or has no batch ID: {$requestId}");
        }

        $limit = min($request->integer('limit', 50), 100);
        $entries = $this->getEntriesByBatchId($batchId, 'log', $limit);

        if (empty($entries)) {
            return Response::text("No logs found for request: {$requestId}");
        }

        $logs = [];
        $levelFilter = $request->get('level');
        $messageFilter = $request->get('message');

        foreach ($entries as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];
            $createdAt = isset($entry->createdAt) ? DateFormatter::format($entry->createdAt) : 'Unknown';

            $level = $content['level'] ?? 'Unknown';
            $message = $content['message'] ?? 'No message';

            // Filter by level if specified
            if ($levelFilter && strtolower($level) !== strtolower($levelFilter)) {
                continue;
            }

            // Filter by message content if specified (case-insensitive partial match)
            if ($messageFilter && stripos($message, $messageFilter) === false) {
                continue;
            }

            $logs[] = [
                'id' => $entry->id,
                'level' => $level,
                'message' => $message,
                'created_at' => $createdAt,
            ];
        }

        if ($this->summaryRequested($request)) {
            return $this->summaryResponse('Logs for Request', $logs, 'level', 'message', [
                'request_id' => $requestId,
                'batch_id' => $batchId,
            ]);
        }

        $table = "Logs for Request: {$requestId}\n";
        $table .= "Batch ID: {$batchId}\n";
        $table .= "Total: " . count($logs) . " logs\n\n";
        $table .= sprintf("%-5s %-10s %-60s %-20s\n", "ID", "Level", "Message", "Created At");
        $table .= str_repeat("-", 100) . "\n";

        foreach ($logs as $log) {
            $message = $this->safeString($log['message']);
            if (strlen($message) > 60) {
                $message = substr($message, 0, 57) . "...";
            }

            $table .= sprintf(
                "%-5s %-10s %-60s %-20s\n",
                $log['id'],
                strtoupper($log['level']),
                $message,
                $log['created_at']
            );
        }

        $table .= "\n\n--- JSON Data ---\n" . json_encode([
            'request_id' => $requestId,
            'batch_id' => $batchId,
            'total' => count($logs),
            'logs' => $logs,
        ], JSON_PRETTY_PRINT);

        return Response::text($table);
    }

    protected function getLogDetails(string $id, EntriesRepository $repository): Response
    {
        $entry = $repository->find($id);
        if (!$entry) {
            return Response::error("Log entry not found: {$id}");
        }

        $content = is_array($entry->content) ? $entry->content : [];
        $createdAt = DateFormatter::format($entry->createdAt);

        $output = "Log Entry Details:\n\n";
        $output .= "ID: {$entry->id}\n";
        $output .= "Level: " . strtoupper($content['level'] ?? 'Unknown') . "\n";
        $output .= "Message: " . ($content['message'] ?? 'No message') . "\n";
        $output .= "Created At: {$createdAt}\n\n";

        if (!empty($content['context'])) {
            $output .= "Context:\n" . json_encode($content['context'], JSON_PRETTY_PRINT) . "\n";
        }

        $output .= "\n\n--- JSON Data ---\n" . json_encode([
            'id' => $entry->id,
            'level' => $content['level'] ?? 'Unknown',
            'message' => $content['message'] ?? 'No message',
            'created_at' => $createdAt,
            'context' => $content['context'] ?? [],
        ], JSON_PRETTY_PRINT);

        return Response::text($output);
    }

    /**
     * Safely converts a value to string for strlen() operations
     */
    protected function safeString($value): string
    {
        if (is_array($value)) {
            return json_encode($value, JSON_PRETTY_PRINT);
        } elseif (is_object($value)) {
            return json_encode($value, JSON_PRETTY_PRINT);
        } elseif (is_null($value)) {
            return '';
        } elseif (is_bool($value)) {
            return $value ? 'true' : 'false';
        } elseif (is_numeric($value)) {
            return (string) $value;
        } else {
            return (string) $value;
        }
    }
}
