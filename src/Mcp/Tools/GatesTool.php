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
 * Tool for interacting with gate checks recorded by Telescope
 */
class GatesTool extends Tool
{
    use PagingSupport;

    protected string $name = 'gates';
    protected string $title = 'Telescope Gates';
    protected string $description = 'Lists and analyzes gate authorization checks recorded by Telescope.';

    public function handle(Request $request, EntriesRepository $repository): Response
    {
        try {
            if ($id = $request->get('id')) {
                return $this->getGateDetails($id, $repository);
            }
            return $this->listGateChecks($request, $repository);
        } catch (\Exception $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('ID of specific gate check'),
            'limit' => $schema->integer()->default(50)->description('Max gate checks'),
            'ability' => $schema->string()->description('Filter by gate ability name, within 100 gate checks at a time (see before)'),
            'result' => $schema->string()->description('Filter by check result (allowed, denied), within 100 gate checks at a time (see before)'),
            'before' => $schema->integer()->description('Only gate checks recorded before this sequence number, the cursor Telescope\'s dashboard uses to load older entries. A filtered search that reads 100 gate checks gives the number to pass here to keep searching'),
        ];
    }

    protected function listGateChecks(Request $request, EntriesRepository $repository): Response
    {
        if ($refused = $this->refuseNegativeLimit($request)) {
            return $refused;
        }

        $limit = min($request->integer('limit', 50), 100);
        $ability = (string) $request->get('ability');
        $result = (string) $request->get('result');

        // GateWatcher records no tags, so filter on the entry content instead.
        $filter = null;
        if ($ability !== '' || $result !== '') {
            $filter = function ($entry) use ($ability, $result): bool {
                $content = is_array($entry->content) ? $entry->content : [];

                if ($ability !== '' && strcasecmp((string) ($content['ability'] ?? ''), $ability) !== 0) {
                    return false;
                }

                return $result === '' || strcasecmp($this->gateResult($content), $result) === 0;
            };
        }

        $read = $this->readEntries($repository, EntryType::GATE, $request, $limit, $filter);
        if ($read['empty']) {
            return Response::text("No gate checks found.");
        }

        $checks = [];
        foreach (array_slice($read['matches'], 0, $limit) as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];
            $checks[] = [
                'id' => $entry->id,
                'ability' => $content['ability'] ?? 'Unknown',
                'result' => ucfirst($this->gateResult($content)),
                'user' => $content['user'] ?? 'Unknown',
                'created_at' => DateFormatter::format($entry->createdAt),
            ];
        }

        $table = "Gate Checks:\n\n";
        $table .= sprintf("%-5s %-30s %-10s %-30s %-20s\n", "ID", "Ability", "Result", "User", "Created At");
        $table .= str_repeat("-", 100) . "\n";

        foreach ($checks as $check) {
            $ability = strlen($check['ability']) > 30 ? substr($check['ability'], 0, 27) . "..." : $check['ability'];
            $user = strlen($check['user']) > 30 ? substr($check['user'], 0, 27) . "..." : $check['user'];
            $resultStr = $check['result'];
            if ($resultStr === 'Denied') {
                $resultStr .= ' [!]';
            }

            $table .= sprintf(
                "%-5s %-30s %-10s %-30s %-20s\n",
                $check['id'],
                $ability,
                $resultStr,
                $user,
                $check['created_at']
            );
        }

        $table .= $this->carryOnNote($read, $limit, 'gate checks');
        $table .= "\n\n--- JSON Data ---\n" . json_encode(['total' => count($checks), 'checks' => $checks], JSON_PRETTY_PRINT);
        return Response::text($table);
    }

    /**
     * GateWatcher stores the result as the string "allowed" or "denied", so a
     * truthy check read every denial as allowed.
     */
    protected function gateResult(array $content): string
    {
        $result = $content['result'] ?? null;

        if (is_string($result)) {
            return strtolower($result) === 'denied' ? 'denied' : 'allowed';
        }

        return $result ? 'allowed' : 'denied';
    }

    protected function getGateDetails(string $id, EntriesRepository $repository): Response
    {
        $entry = $repository->find($id);
        if (!$entry) {
            return Response::error("Gate check not found: {$id}");
        }

        $content = is_array($entry->content) ? $entry->content : [];
        $createdAt = DateFormatter::format($entry->createdAt);

        $output = "Gate Check Details:\n\n";
        $output .= "ID: {$entry->id}\n";
        $output .= "Ability: " . ($content['ability'] ?? 'Unknown') . "\n";
        $output .= "Result: " . ucfirst($this->gateResult($content)) . "\n";
        $output .= "User: " . ($content['user'] ?? 'Unknown') . "\n";
        $output .= "Created At: {$createdAt}\n\n";

        if (!empty($content['arguments'])) {
            $output .= "Arguments:\n" . json_encode($content['arguments'], JSON_PRETTY_PRINT) . "\n\n";
        }

        if (!empty($content['context'])) {
            $output .= "Context:\n" . json_encode($content['context'], JSON_PRETTY_PRINT) . "\n";
        }

        $jsonData = [
            'id' => $entry->id,
            'ability' => $content['ability'] ?? 'Unknown',
            'result' => ucfirst($this->gateResult($content)),
            'user' => $content['user'] ?? 'Unknown',
            'created_at' => $createdAt,
        ];

        $output .= "\n\n--- JSON Data ---\n" . json_encode($jsonData, JSON_PRETTY_PRINT);
        return Response::text($output);
    }
}
