<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Telescope\EntryType;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\BatchQuerySupport;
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
    use BatchQuerySupport;
    use TimeRangeSupport;

    protected string $name = 'overview';
    protected string $title = 'Telescope Overview';
    protected string $description = 'One-call picture of Telescope activity for a time window: exact counts per entry type, top exception classes, the slowest request and failed jobs.';

    public function handle(Request $request, $repository): Response
    {
        try {
            $timezone = config('app.timezone', 'UTC');

            [$since, $until] = $this->timeRange($request);

            $until ??= now($timezone);
            $since ??= $until->copy()->subDay();

            // timeRange() only compares both bounds when the caller supplied
            // them; re-check after defaults so `since: 2030-01-01` without
            // `until` is rejected too instead of returning a false empty.
            if ($since->gt($until)) {
                return Response::error('Error: since must be earlier than or equal to until.');
            }

            $counts = $this->countsByType($since, $until);
            $scans = [
                'exceptions' => $this->derive($repository, EntryType::EXCEPTION, $since, $until, $request),
                'requests' => $this->derive($repository, EntryType::REQUEST, $since, $until, $request),
                'jobs' => $this->derive($repository, EntryType::JOB, $since, $until, $request, fn($entry) => strtolower((string) ($entry->content['status'] ?? '')) === 'failed'),
            ];

            $topExceptions = [];
            foreach ($scans['exceptions']['matches'] as $entry) {
                $class = ResultSummarizer::key($entry->content['class'] ?? 'Unknown');
                $topExceptions[$class] = ($topExceptions[$class] ?? 0) + 1;
            }

            // Percentages are relative to every scanned exception, not to the
            // top handful the output shows.
            $totalExceptions = array_sum($topExceptions);
            arsort($topExceptions);
            $topExceptions = array_slice($topExceptions, 0, 5, true);

            $slowest = null;
            foreach ($scans['requests']['matches'] as $entry) {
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

            return $this->render($since, $until, $counts, $topExceptions, $totalExceptions, $scans, $slowest);
        } catch (\Throwable $e) {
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
     *
     * `should_display_on_index` replicates the filter the repository applies
     * to every listing without a tag/batch (EntryModel::filter), so these
     * numbers are the ones a drill-down would show.
     */
    protected function countsByType($since, $until): array
    {
        $timezone = config('app.timezone', 'UTC');

        return DB::connection($this->getTelescopeConnection())
            ->table('telescope_entries')
            ->where('created_at', '>=', $since->copy()->setTimezone($timezone)->format('Y-m-d H:i:s'))
            ->where('created_at', '<=', $until->copy()->setTimezone($timezone)->format('Y-m-d H:i:s'))
            ->where('should_display_on_index', true)
            ->groupBy('type')
            ->selectRaw('type, COUNT(*) as total')
            ->pluck('total', 'type')
            ->all();
    }

    /**
     * Content-derived numbers scan the entry stream like the list tools do,
     * stopping at the trait's page safety cap.
     */
    protected function derive($repository, string $type, $since, $until, Request $request, ?callable $filter = null): array
    {
        // $limit is unused by the bounded reader; the scan is bounded by the
        // window and the trait's page safety cap.
        return $this->readEntriesInTimeRange(
            $repository,
            $type,
            $request,
            1,
            $filter,
            $since,
            $until
        );
    }

    protected function render($since, $until, array $counts, array $topExceptions, int $totalExceptions, array $scans, ?array $slowest): Response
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
            $output .= "\nTop exception classes (of {$totalExceptions} scanned):\n";
            foreach ($topExceptions as $class => $count) {
                $percent = $totalExceptions > 0 ? number_format($count / $totalExceptions * 100, 1) : '0.0';
                $output .= "- " . ResultSummarizer::short($class, 60) . ": {$count} ({$percent}%)\n";
            }
        }

        if ($slowest !== null) {
            $output .= "\nSlowest request: {$slowest['method']} {$slowest['uri']} — "
                . number_format($slowest['duration'], 2) . " ms\n";
            $output .= "  id: {$slowest['id']} (recorded at {$slowest['created_at']})\n";
        }

        $failedJobs = count($scans['jobs']['matches']);
        if ($failedJobs > 0) {
            $output .= "\nFailed jobs: {$failedJobs}\n";
        }

        $incomplete = array_filter($scans, fn(array $scan) => ! $scan['exhausted']);
        if ($incomplete !== []) {
            $summary = implode(', ', array_map(
                fn(string $type, array $scan) => "{$type}: {$scan['read']}",
                array_keys($incomplete),
                $incomplete
            ));
            $output .= "\nNote: the derived numbers above are partial — the scan hit the safety cap on {$summary} entries. "
                . "Narrow the window with since/until for a complete scan.\n";
        }

        $output .= "\nNext steps:\n";
        $output .= "- exceptions --mode summary to see all classes in the window\n";
        if ($slowest !== null) {
            $output .= "- queries --request_id {$slowest['id']} for the slowest request's queries\n";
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
                'exceptions_scanned' => $scans['exceptions']['read'],
                'exceptions_complete' => $scans['exceptions']['exhausted'],
                'requests_scanned' => $scans['requests']['read'],
                'requests_complete' => $scans['requests']['exhausted'],
                'jobs_scanned' => $scans['jobs']['read'],
                'jobs_complete' => $scans['jobs']['exhausted'],
            ],
            'slowest_request' => $slowest,
            'failed_jobs' => $failedJobs,
        ];

        return Response::text($output . "\n\n--- JSON Data ---\n" . json_encode($json, JSON_PRETTY_PRINT));
    }
}
