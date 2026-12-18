<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Telescope\EntryType;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\TimeRangeSupport;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;
use LucianoTonet\TelescopeMcp\Support\ResultSummarizer;

/**
 * Tool that returns the full picture of Telescope activity for a window in one
 * call: exact per-type counts, top exception classes, the slowest request and
 * failed jobs — instead of five separate tool calls.
 */
class OverviewTool extends Tool
{
    use TimeRangeSupport;

    protected string $name = 'overview';
    protected string $title = 'Telescope Overview';
    protected string $description = 'One-call picture of Telescope activity for a time window: exact counts per entry type, top exception classes, the slowest request and failed jobs.';

    public function handle(Request $request, $repository): Response
    {
        try {
            [$since, $until] = $this->timeRange($request);

            $until ??= now();
            $since ??= $until->copy()->subDay();

            $counts = $this->countsByType($since, $until);
            $exceptions = $this->derive($repository, EntryType::EXCEPTION, $since, $until, $request);
            $requests = $this->derive($repository, EntryType::REQUEST, $since, $until, $request);
            $jobs = $this->derive($repository, EntryType::JOB, $since, $until, $request, fn($entry) => strtolower((string) ($entry->content['status'] ?? '')) === 'failed');

            $topExceptions = [];
            foreach ($exceptions['matches'] as $entry) {
                $class = ResultSummarizer::key($entry->content['class'] ?? 'Unknown');
                $topExceptions[$class] = ($topExceptions[$class] ?? 0) + 1;
            }
            arsort($topExceptions);
            $topExceptions = array_slice($topExceptions, 0, 5, true);

            $slowest = null;
            foreach ($requests['matches'] as $entry) {
                $duration = $entry->content['duration'] ?? 0;
                if ($slowest === null || $duration > $slowest['duration']) {
                    $slowest = [
                        'id' => $entry->id,
                        'method' => $entry->content['method'] ?? 'Unknown',
                        'uri' => $entry->content['uri'] ?? 'Unknown',
                        'duration' => $duration,
                        'created_at' => DateFormatter::format($entry->createdAt ?? null),
                    ];
                }
            }

            return $this->render($since, $until, $counts, $topExceptions, $exceptions, $requests, $jobs, $slowest, count($jobs['matches']));
        } catch (\Exception $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'since' => $schema->string()->description('Start of the window (anything Carbon can parse, e.g. "2026-02-24 15:00:00" or "-24 hours"). Defaults to 24 hours ago'),
            'until' => $schema->string()->description('End of the window. Defaults to now'),
        ];
    }

    /**
     * Exact counts per entry type: one indexed SQL GROUP BY over the window.
     */
    protected function countsByType($since, $until): array
    {
        return DB::connection(config('telescope.storage.database.connection', config('database.default')))
            ->table('telescope_entries')
            ->where('created_at', '>=', $since->format('Y-m-d H:i:s'))
            ->where('created_at', '<=', $until->format('Y-m-d H:i:s'))
            ->groupBy('type')
            ->selectRaw('type, COUNT(*) as total')
            ->pluck('total', 'type')
            ->all();
    }

    /**
     * Content-derived numbers scan the entry stream like the list tools do, so
     * the output can say exactly what was scanned.
     *
     * @param  (callable(object): bool)|null  $filter
     */
    protected function derive($repository, string $type, $since, $until, Request $request, ?callable $filter = null): array
    {
        return $this->readEntriesInTimeRange(
            $repository,
            $type,
            $request,
            1000,
            $filter,
            $since,
            $until
        );
    }

    protected function render($since, $until, array $counts, array $topExceptions, array $exceptions, array $requests, array $jobs, ?array $slowest, int $failedJobs): Response
    {
        $output = "Telescope Overview:\n\n";
        $output .= 'Window: ' . DateFormatter::format($since) . ' → ' . DateFormatter::format($until) . "\n\n";

        $output .= "Counts (exact SQL):\n";
        if ($counts === []) {
            $output .= "- No entries in the window.\n";
        } else {
            arsort($counts);
            foreach ($counts as $type => $total) {
                $output .= "- {$type}: {$total}\n";
            }
        }

        if ($topExceptions !== []) {
            $total = array_sum($topExceptions);
            $output .= "\nTop exception classes (derived from {$exceptions['read']} scanned):\n";
            foreach ($topExceptions as $class => $count) {
                $percent = $total > 0 ? number_format($count / $total * 100, 1) : '0.0';
                $output .= "- " . ResultSummarizer::short($class, 60) . ": {$count} ({$percent}%)\n";
            }
        }

        if ($slowest !== null) {
            $output .= "\nSlowest request: {$slowest['method']} {$slowest['uri']} — "
                . number_format($slowest['duration'], 2) . " ms\n";
            $output .= "  id: {$slowest['id']} (recorded at {$slowest['created_at']})\n";
        }

        if ($failedJobs > 0) {
            $output .= "\nFailed jobs: {$failedJobs}\n";
        }

        $output .= "\nNext steps:\n";
        $output .= "- exceptions --mode summary to see all classes in the window\n";
        if ($slowest !== null) {
            $output .= "- queries --request_id {$slowest['id']} --repeated true to check for N+1 on the slowest request\n";
        }
        $output .= "- logs --since '" . DateFormatter::format($since) . "' for the window's log entries\n";

        $json = [
            'window' => [
                'since' => DateFormatter::format($since),
                'until' => DateFormatter::format($until),
            ],
            'counts' => (object) $counts,
            'top_exceptions' => (object) $topExceptions,
            'derived_from' => [
                'exceptions_scanned' => $exceptions['read'],
                'requests_scanned' => $requests['read'],
                'jobs_scanned' => $jobs['read'],
            ],
            'slowest_request' => $slowest,
            'failed_jobs' => $failedJobs,
        ];

        return Response::text($output . "\n\n--- JSON Data ---\n" . json_encode($json, JSON_PRETTY_PRINT));
    }
}
