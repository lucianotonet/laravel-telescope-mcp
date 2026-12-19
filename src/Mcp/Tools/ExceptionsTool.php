<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\BatchQuerySupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\TimeRangeSupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\SummarySupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\UserTagSupport;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;

/**
 * Tool for interacting with exceptions recorded by Telescope
 */
class ExceptionsTool extends Tool
{
    use BatchQuerySupport;
    use TimeRangeSupport;
    use SummarySupport;
    use UserTagSupport;

    protected string $name = 'exceptions';
    protected string $title = 'Telescope Exceptions';
    protected string $description = 'Displays exceptions recorded by Telescope, allowing you to view complete details of application errors.';

    public function handle(Request $request, EntriesRepository $repository): Response
    {
        try {
            if ($id = $request->get('id')) {
                return $this->refuseTimeRangeWith($request, 'id')
                    ?? $this->refuseUserTagWith($request, 'id')
                    ?? $this->getExceptionDetails($id, $repository);
            }

            if ($requestId = $request->get('request_id')) {
                return $this->refuseTimeRangeWith($request, 'request_id')
                    ?? $this->refuseUserTagWith($request, 'request_id')
                    ?? $this->listExceptionsForRequest($requestId, $request, $repository);
            }

            return $this->listExceptions($request, $repository);
        } catch (\Exception $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('ID of specific exception to view details'),
            'request_id' => $schema->string()->description('Filter exceptions by the request ID they belong to (uses batch_id grouping)'),
            'limit' => $schema->integer()->default(50)->description('Maximum number of exceptions to return'),
            'before' => $schema->integer()->description('Only exceptions recorded before this sequence number, the continuation cursor a since/until search gives when it stopped early'),
            'since' => $schema->string()->description('Only exceptions recorded at or after this date (anything Carbon can parse, e.g. "2026-02-24 15:00:00" or "-24 hours"). Can\'t be combined with id or request_id'),
            'until' => $schema->string()->description('Only exceptions recorded at or before this date. Can\'t be combined with id or request_id'),
            'mode' => $schema->string()->enum(['full', 'summary'])->default('full')->description('Use summary for counts by exception class plus a few recent examples instead of the full table and JSON'),
            'user' => $schema->string()->description('Only exceptions recorded under this authenticated user ID (a number, UUID or ULID; Telescope records an Auth:{id} tag on entries made while the default guard had a user). Can\'t be combined with id or request_id'),
        ];
    }

    protected function listExceptions(Request $request, EntriesRepository $repository): Response
    {
        $limit = min($request->integer('limit', 50), 100);

        [$since, $until] = $this->timeRange($request);
        $bounded = $since !== null || $until !== null || $request->get('before') !== null;
        $userTag = $this->userTag($request);

        if ($bounded) {
            $read = $this->readEntriesInTimeRange($repository, EntryType::EXCEPTION, $request, $limit, null, $since, $until, tag: $userTag);
            $entries = array_slice($read['matches'], 0, $limit);
        } else {
            $read = null;
            $options = new EntryQueryOptions();
            $options->limit($limit);
            if ($userTag !== null) {
                $options->tag($userTag);
            }
            // The repository returns a Collection, which empty() never treats
            // as empty — count it for the tagged empty message.
            $entries = $repository->get(EntryType::EXCEPTION, $options)->all();
        }

        if (empty($entries)) {
            if ($userTag !== null) {
                return Response::text($this->emptyForUserMessage('exceptions', $userTag));
            }

            if ($bounded && $read !== null && $read['read'] > 0) {
                return Response::text(
                    "No exceptions found in the requested window.\n" . $this->timeRangeNote($read, $limit, 'exceptions')
                );
            }
        }
        $exceptions = [];

        foreach ($entries as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];

            $createdAt = DateFormatter::format($entry->createdAt);

            $className = $content['class'] ?? 'Unknown';
            $message = $content['message'] ?? 'No message';
            $file = $content['file'] ?? 'Unknown';
            $line = $content['line'] ?? 0;

            $exceptions[] = [
                'id' => $entry->id,
                'class' => $className,
                'message' => $message,
                'file' => $file,
                'line' => $line,
                'occurred_at' => $createdAt,
            ];
        }

        $userNote = $userTag !== null ? $this->userFilterNote($userTag) : '';

        if ($this->summaryRequested($request)) {
            return $this->summaryResponse(
                'Application Exceptions',
                $exceptions,
                'class',
                'message',
                $userTag !== null ? ['user_tag' => $userTag] : [],
                null,
                'occurred_at',
                ($bounded ? $this->timeRangeNote($read, $limit, 'exceptions') : '') . $userNote
            );
        }

        $table = "Application Exceptions:\n\n";
        $table .= sprintf("%-5s %-30s %-40s %-20s\n", "ID", "Exception", "Message", "Occurred At");
        $table .= str_repeat("-", 100) . "\n";

        foreach ($exceptions as $exception) {
            $message = $exception['message'];
            $message = $this->safeString($message);
            if (strlen($message) > 40) {
                $message = substr($message, 0, 37) . "...";
            }

            $className = $exception['class'];
            if (strpos($className, '\\') !== false) {
                $parts = explode('\\', $className);
                $className = end($parts);
            }

            $table .= sprintf(
                "%-5s %-30s %-40s %-20s\n",
                $exception['id'],
                substr($className, 0, 30),
                $message,
                $exception['occurred_at']
            );
        }

        if ($bounded) {
            $table .= $this->timeRangeNote($read, $limit, 'exceptions');
        }
        $table .= $userNote;

        $combinedText = $table . "\n\n--- JSON Data ---\n" . json_encode(array_filter([
            'total' => count($exceptions),
            'exceptions' => $exceptions,
            'user_tag' => $userTag,
        ], fn($value) => $value !== null), JSON_PRETTY_PRINT);

        return Response::text($combinedText);
    }

    protected function listExceptionsForRequest(string $requestId, Request $request, EntriesRepository $repository): Response
    {
        $batchId = $this->getBatchIdForRequest($requestId);

        if (!$batchId) {
            return Response::error("Request not found or has no batch ID: {$requestId}");
        }

        $limit = min($request->integer('limit', 50), 100);

        $entries = $this->getEntriesByBatchId($batchId, 'exception', $limit);

        if (empty($entries)) {
            return Response::text("No exceptions found for request: {$requestId}");
        }

        $exceptions = [];

        foreach ($entries as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];
            $createdAt = isset($entry->createdAt) ? DateFormatter::format($entry->createdAt) : 'Unknown';

            $className = $content['class'] ?? 'Unknown';
            $message = $content['message'] ?? 'No message';
            $file = $content['file'] ?? 'Unknown';
            $line = $content['line'] ?? 0;

            $exceptions[] = [
                'id' => $entry->id,
                'class' => $className,
                'message' => $message,
                'file' => $file,
                'line' => $line,
                'occurred_at' => $createdAt,
            ];
        }

        if ($this->summaryRequested($request)) {
            return $this->summaryResponse('Exceptions for Request', $exceptions, 'class', 'message', [
                'request_id' => $requestId,
                'batch_id' => $batchId,
            ], null, 'occurred_at');
        }

        $table = "Exceptions for Request: {$requestId}\n";
        $table .= "Batch ID: {$batchId}\n";
        $table .= "Total: " . count($exceptions) . " exceptions\n\n";
        $table .= sprintf("%-5s %-30s %-40s %-20s\n", "ID", "Exception", "Message", "Occurred At");
        $table .= str_repeat("-", 100) . "\n";

        foreach ($exceptions as $exception) {
            $message = $exception['message'];
            $message = $this->safeString($message);
            if (strlen($message) > 40) {
                $message = substr($message, 0, 37) . "...";
            }

            $className = $exception['class'];
            if (strpos($className, '\\') !== false) {
                $parts = explode('\\', $className);
                $className = end($parts);
            }

            $table .= sprintf(
                "%-5s %-30s %-40s %-20s\n",
                $exception['id'],
                substr($className, 0, 30),
                $message,
                $exception['occurred_at']
            );
        }

        $combinedText = $table . "\n\n--- JSON Data ---\n" . json_encode([
            'request_id' => $requestId,
            'batch_id' => $batchId,
            'total' => count($exceptions),
            'exceptions' => $exceptions,
        ], JSON_PRETTY_PRINT);

        return Response::text($combinedText);
    }

    protected function getExceptionDetails(string $id, EntriesRepository $repository): Response
    {
        $entry = $repository->find($id);

        if (!$entry) {
            return Response::error("Exception not found: {$id}");
        }

        $content = is_array($entry->content) ? $entry->content : [];

        $createdAt = DateFormatter::format($entry->createdAt);

        $output = "Exception Details:\n\n";
        $output .= "ID: {$entry->id}\n";
        $output .= "Type: " . ($content['class'] ?? 'Unknown') . "\n";
        $output .= "Message: " . ($content['message'] ?? 'No message') . "\n";
        $output .= "File: " . ($content['file'] ?? 'Unknown') . "\n";
        $output .= "Line: " . ($content['line'] ?? 'Unknown') . "\n";

        $output .= "Occurred At: {$createdAt}\n\n";

        if (isset($content['trace']) && is_array($content['trace'])) {
            $output .= "Stack Trace:\n";

            foreach ($content['trace'] as $index => $frame) {
                $file = $frame['file'] ?? 'Unknown';
                $line = $frame['line'] ?? 'Unknown';
                $function = $frame['function'] ?? 'Unknown';
                $class = $frame['class'] ?? '';
                $type = $frame['type'] ?? '';

                $output .= sprintf(
                    "#%d %s%s%s() at %s:%s\n",
                    $index,
                    $class,
                    $type,
                    $function,
                    $file,
                    $line
                );
            }
        }

        if (isset($content['context']) && is_array($content['context'])) {
            $output .= "\nContext:\n";
            $output .= json_encode($content['context'], JSON_PRETTY_PRINT);
        }

        $combinedText = $output . "\n\n--- JSON Data ---\n" . json_encode([
            'id' => $entry->id,
            'class' => $content['class'] ?? 'Unknown',
            'message' => $content['message'] ?? 'No message',
            'file' => $content['file'] ?? 'Unknown',
            'line' => $content['line'] ?? 'Unknown',
            'occurred_at' => $createdAt,
            'trace' => $content['trace'] ?? [],
            'context' => $content['context'] ?? [],
        ], JSON_PRETTY_PRINT);

        return Response::text($combinedText);
    }

    /**
     * Safely converts a value to a string
     */
    protected function safeString($value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_null($value)) {
            return '';
        }

        if (is_array($value) || is_object($value)) {
            return json_encode($value);
        }

        return (string) $value;
    }
}
