<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\PagingSupport;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;

/**
 * Tool for interacting with Redis operations recorded by Telescope
 */
class RedisTool extends Tool
{
    use PagingSupport;

    protected string $name = 'redis';
    protected string $title = 'Telescope Redis';
    protected string $description = 'Lists and analyzes Redis operations recorded by Telescope.';

    public function handle(Request $request, EntriesRepository $repository): Response
    {
        try {
            if ($id = $request->get('id')) {
                return $this->getRedisDetails($id, $repository);
            }
            return $this->listRedisOperations($request, $repository);
        } catch (\Exception $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('ID of specific Redis operation'),
            'limit' => $schema->integer()->default(50)->description('Max operations'),
            'command' => $schema->string()->description('Filter by Redis command (e.g., GET, SET, DEL), within 100 operations at a time (see before)'),
            'before' => $schema->integer()->description('Only Redis operations recorded before this sequence number, the cursor Telescope\'s dashboard uses to load older entries. A filtered search that reads 100 operations gives the number to pass here to keep searching'),
        ];
    }

    protected function listRedisOperations(Request $request, EntriesRepository $repository): Response
    {
        if ($refused = $this->refuseNegativeLimit($request)) {
            return $refused;
        }

        $limit = min($request->integer('limit', 50), 100);
        $command = (string) $request->get('command');

        // RedisWatcher records no tags. It stores the whole command line, so
        // match the command name, its first word.
        $filter = null;
        if ($command !== '') {
            $filter = function ($entry) use ($command): bool {
                $content = is_array($entry->content) ? $entry->content : [];

                return strcasecmp(strtok(trim((string) ($content['command'] ?? '')), ' ') ?: '', $command) === 0;
            };
        }

        $read = $this->readEntries($repository, EntryType::REDIS, $request, $limit, $filter);
        if ($read['empty']) {
            return Response::text("No Redis operations found.");
        }

        $operations = [];
        foreach (array_slice($read['matches'], 0, $limit) as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];
            $operations[] = [
                'id' => $entry->id,
                'command' => $content['command'] ?? 'Unknown',
                'parameters' => $content['parameters'] ?? [],
                'duration' => $content['duration'] ?? 0,
                'created_at' => DateFormatter::format($entry->createdAt ?? null),
            ];
        }

        $table = "Redis Operations:\n\n";
        $table .= sprintf("%-5s %-15s %-50s %-10s %-20s\n", "ID", "Command", "Parameters", "Time (ms)", "Created At");
        $table .= str_repeat("-", 120) . "\n";

        foreach ($operations as $op) {
            $params = implode(' ', array_map(function ($param) {
                $paramStr = is_string($param) ? $param : json_encode($param);
                return strlen($paramStr) > 20 ? substr($paramStr, 0, 17) . "..." : $paramStr;
            }, $op['parameters']));

            if (strlen($params) > 50) {
                $params = substr($params, 0, 47) . "...";
            }

            $table .= sprintf(
                "%-5s %-15s %-50s %-10s %-20s\n",
                $op['id'],
                $op['command'],
                $params,
                number_format($op['duration'], 2),
                $op['created_at']
            );
        }

        $table .= $this->carryOnNote($read, $limit, 'Redis operations');
        $table .= "\n\n--- JSON Data ---\n" . json_encode(['total' => count($operations), 'operations' => $operations], JSON_PRETTY_PRINT);
        return Response::text($table);
    }

    protected function getRedisDetails(string $id, EntriesRepository $repository): Response
    {
        $entry = $repository->find($id);
        if (!$entry) {
            return Response::error("Redis operation not found: {$id}");
        }

        $content = is_array($entry->content) ? $entry->content : [];
        $createdAt = DateFormatter::format($entry->createdAt ?? null);

        $output = "Redis Operation Details:\n\n";
        $output .= "ID: {$entry->id}\n";
        $output .= "Command: " . ($content['command'] ?? 'Unknown') . "\n";
        $output .= "Duration: " . number_format(($content['duration'] ?? 0), 2) . " ms\n";
        $output .= "Created At: {$createdAt}\n\n";

        if (!empty($content['parameters'])) {
            $output .= "Parameters:\n";
            foreach ($content['parameters'] as $index => $param) {
                $output .= sprintf("%d: %s\n", $index + 1, is_string($param) ? $param : json_encode($param));
            }
            $output .= "\n";
        }

        if (!empty($content['connection'])) {
            $output .= "Connection: " . $content['connection'] . "\n\n";
        }

        if (isset($content['result'])) {
            $output .= "Result:\n" . json_encode($content['result'], JSON_PRETTY_PRINT) . "\n";
        }

        $jsonData = [
            'id' => $entry->id,
            'command' => $content['command'] ?? 'Unknown',
            'duration' => $content['duration'] ?? 0,
            'created_at' => $createdAt,
            'parameters' => $content['parameters'] ?? [],
            'connection' => $content['connection'] ?? null,
            'result' => $content['result'] ?? null,
        ];

        $output .= "\n\n--- JSON Data ---\n" . json_encode($jsonData, JSON_PRETTY_PRINT);
        return Response::text($output);
    }
}
