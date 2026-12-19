<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools;

use Carbon\CarbonInterface;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Telescope\Contracts\EntriesRepository;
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

    /** Keep the exact SQL count and pair of bounded scans from covering an unbounded range. */
    protected const MAX_WINDOW_DAYS = 366;

    public function handle(Request $request, EntriesRepository $repository): Response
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

            if ($until->gt($since->copy()->addDays(self::MAX_WINDOW_DAYS))) {
                return Response::error('Error: window too large for overview (max 366 days); narrow since/until.');
            }

            $lowerBound = $this->sqlLowerBound($since->copy()->setTimezone($timezone));
            $upperBound = $until->copy()->setTimezone($timezone)->format('Y-m-d H:i:s');
            if ($this->fallbackHourOverlap($since->copy()->setTimezone($timezone), $until->copy()->setTimezone($timezone), $lowerBound, $upperBound) === 'boundary') {
                return Response::error('Error: since or until falls inside a daylight-saving fallback hour in the application timezone and cannot be represented unambiguously against stored timestamps; narrow or widen the window past that hour.');
            }

            $counts = $this->countsByType($lowerBound, $upperBound);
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
            'since' => $schema->string()->description('Start of the window (anything Carbon can parse, e.g. "2026-02-24 15:00:00" or "-24 hours"). Defaults to 24 hours ago; max window span is 366 days'),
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
    protected function countsByType(string $lowerBound, string $upperBound): array
    {
        return DB::connection($this->getTelescopeConnection())
            ->table('telescope_entries')
            ->where('created_at', '>=', $lowerBound)
            ->where('created_at', '<=', $upperBound)
            ->where('should_display_on_index', true)
            ->groupBy('type')
            ->selectRaw('type, COUNT(*) as total')
            ->pluck('total', 'type')
            ->all();
    }

    /**
     * Stored timestamps have whole-second precision: a fractional lower bound
     * rounds up to the next second (so an entry in the preceding second is
     * excluded), while whole-second bounds stay inclusive.
     */
    protected function sqlLowerBound(CarbonInterface $since): string
    {
        if ((int) $since->format('u') > 0) {
            return $since->copy()->startOfSecond()->addSecond()->format('Y-m-d H:i:s');
        }

        return $since->format('Y-m-d H:i:s');
    }

    /**
     * Telescope stores `created_at` as naive wall-clock strings in the app
     * timezone. When a boundary falls inside a daylight-saving fallback hour
     * (or the formatted bounds invert), SQL cannot isolate the requested
     * instant — return 'boundary' so the caller gets an error.
     *
     * @return 'none'|'boundary'
     */
    protected function fallbackHourOverlap(CarbonInterface $since, CarbonInterface $until, string $lowerBound, string $upperBound): string
    {
        $localSince = $since->format('Y-m-d H:i:s');

        if ($localSince > $upperBound) {
            return 'boundary';
        }

        try {
            $transitions = $since->getTimezone()->getTransitions(
                $since->getTimestamp() - 86400,
                $until->getTimestamp() + 86400
            );
        } catch (\Throwable $e) {
            return 'none';
        }

        if (! is_array($transitions) || count($transitions) < 2) {
            return 'none';
        }

        for ($i = 1; $i < count($transitions); $i++) {
            $oldOffset = $transitions[$i - 1]['offset'];
            $newOffset = $transitions[$i]['offset'];

            if ($newOffset >= $oldOffset) {
                continue;
            }

            $repeatedStart = gmdate('Y-m-d H:i:s', $transitions[$i]['ts'] + $newOffset);
            $repeatedEnd = gmdate('Y-m-d H:i:s', $transitions[$i]['ts'] + $oldOffset);

            $inRepeated = fn(string $value): bool => $value >= $repeatedStart && $value < $repeatedEnd;

            if ($inRepeated($localSince) || $inRepeated($lowerBound) || $inRepeated($upperBound)) {
                return 'boundary';
            }
        }

        return 'none';
    }

    /**
     * Content-derived numbers scan the entry stream like the list tools do,
     * stopping at actual exhaustion or the trait's page safety cap.
     */
    protected function derive(EntriesRepository $repository, string $type, $since, $until, Request $request, ?callable $filter = null): array
    {
        // $limit is unused by the bounded reader; $allowEarlyStop is false so
        // out-of-order buffered writes cannot cause a premature `complete=true`.
        return $this->readEntriesInTimeRange(
            $repository,
            $type,
            $request,
            1,
            $filter,
            $since,
            $until,
            100,
            null,
            false
        );
    }

    protected function render($since, $until, array $counts, array $topExceptions, int $totalExceptions, array $scans, ?array $slowest): Response
    {
        $formatBound = fn(CarbonInterface $value): string => (int) $value->format('u') > 0
            ? $value->format('Y-m-d H:i:s.u')
            : DateFormatter::format($value);
        $sinceFormatted = $formatBound($since);
        $untilFormatted = $formatBound($until);

        $output = "Telescope Overview:\n\n";
        $output .= "Window: {$sinceFormatted} → {$untilFormatted}\n\n";

        $output .= "Counts (exact SQL, index-visible):\n";
        if ($counts === []) {
            $output .= "- No entries in the window.\n";
        } else {
            arsort($counts);
            foreach ($counts as $type => $total) {
                $output .= "- {$type}: {$total}\n";
            }
        }
        $output .= "\nCounts only include entries Telescope keeps on its index (should_display_on_index); earlier occurrences of a repeated exception family may be excluded.\n";

        if ($topExceptions !== []) {
            $output .= "\nTop exception classes ({$totalExceptions} in window):\n";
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
                . "The scan reads up to 5000 newest entries per type regardless of the window, so narrowing since/until alone cannot recover entries past the cap; "
                . "use the dedicated exceptions, requests or jobs tool with its filters and before cursor to page further back.\n";
        }

        $output .= "\nNext steps:\n";
        $output .= "- exceptions --mode summary --since '{$sinceFormatted}' --until '{$untilFormatted}' to see all classes in the window\n";
        if ($slowest !== null) {
            $output .= "- queries --request_id {$slowest['id']} for the slowest request's queries\n";
        }
        $output .= "- logs --since '{$sinceFormatted}' --until '{$untilFormatted}' for the window's log entries\n";

        $json = [
            'window' => [
                'since' => $sinceFormatted,
                'until' => $untilFormatted,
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
