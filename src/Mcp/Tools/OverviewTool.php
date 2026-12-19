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

    /** Page size used by the bounded derived scans; the cap is MAX_TIME_RANGE_PAGES pages. */
    protected const SCAN_PAGE_SIZE = 100;

    public function handle(Request $request, EntriesRepository $repository): Response
    {
        try {
            $timezone = config('app.timezone', 'UTC');

            if ($request->get('before') !== null) {
                return Response::error("Error: before can't be combined with overview; use since/until to bound the window.");
            }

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

            $snapshotSequence = $this->snapshotSequence();
            $counts = $this->countsByType($lowerBound, $upperBound, $snapshotSequence);
            $scanStartBefore = $snapshotSequence !== null ? $snapshotSequence + 1 : null;

            $exceptionCounts = [];
            $slowest = null;
            $failedJobs = 0;

            $scans = [
                'exceptions' => $this->derive(
                    $repository,
                    EntryType::EXCEPTION,
                    $since,
                    $until,
                    $request,
                    function ($entry) use (&$exceptionCounts): bool {
                        $class = ResultSummarizer::key($entry->content['class'] ?? 'Unknown');
                        $exceptionCounts[$class] = ($exceptionCounts[$class] ?? 0) + 1;

                        return false;
                    },
                    $scanStartBefore
                ),
                'requests' => $this->derive(
                    $repository,
                    EntryType::REQUEST,
                    $since,
                    $until,
                    $request,
                    function ($entry) use (&$slowest): bool {
                        $duration = $entry->content['duration'] ?? 0;
                        if ($slowest === null || $duration > $slowest['duration']) {
                            $slowest = [
                                'id' => $entry->id,
                                'method' => ResultSummarizer::short($entry->content['method'] ?? 'Unknown', 20),
                                'uri' => ResultSummarizer::short($entry->content['uri'] ?? 'Unknown', 120),
                                'duration' => $duration,
                                'created_at' => DateFormatter::format($entry->createdAt ?? null),
                            ];
                        }

                        return false;
                    },
                    $scanStartBefore
                ),
                'jobs' => $this->derive(
                    $repository,
                    EntryType::JOB,
                    $since,
                    $until,
                    $request,
                    function ($entry) use (&$failedJobs): bool {
                        if (strtolower((string) ($entry->content['status'] ?? '')) === 'failed') {
                            $failedJobs++;
                        }

                        return false;
                    },
                    $scanStartBefore
                ),
            ];

            // Re-count the index-visible rows after the scans: a new
            // occurrence of a repeated exception family can hide an older
            // in-snapshot row while scanning. Taking the smaller visible
            // count keeps that case complete instead of reporting a false
            // partial scan; rows simply unreadable by the repository remain
            // counted and still surface as partial coverage.
            $scanTypes = [EntryType::EXCEPTION, EntryType::REQUEST, EntryType::JOB];
            $visibleAfterScans = array_fill_keys($scanTypes, 0);
            foreach ($this->indexVisibleCounts($lowerBound, $upperBound, $snapshotSequence, $scanTypes) as $type => $total) {
                if (array_key_exists($type, $visibleAfterScans)) {
                    $visibleAfterScans[$type] = $total;
                }
            }
            foreach ($visibleAfterScans as $type => $total) {
                if (array_key_exists($type, $counts['visible'])) {
                    $counts['visible'][$type] = min($counts['visible'][$type], $total);
                }
            }

            $topExceptions = $exceptionCounts;
            // Percentages are relative to every index-visible exception in the
            // window, not to the top handful the output shows.
            $totalExceptions = array_sum($topExceptions);
            arsort($topExceptions);
            $topExceptions = array_slice($topExceptions, 0, 5, true);

            return $this->render($since, $until, $counts, $topExceptions, $totalExceptions, $scans, $slowest, $failedJobs);
        } catch (\InvalidArgumentException $e) {
            return Response::error('Error: ' . $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return Response::error('Error: failed to build overview. Check the server logs for details.');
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
     * Sequence snapshot capping both the exact SQL counts and the derived
     * scans, so a row inserted after the count cannot be covered by a capped
     * scan and mask an unread older in-window row.
     */
    protected function snapshotSequence(): ?int
    {
        $max = DB::connection($this->getTelescopeConnection())
            ->table('telescope_entries')
            ->max('sequence');

        return $max === null ? null : (int) $max;
    }

    /**
     * Exact counts per entry type: one indexed SQL GROUP BY over the window,
     * returning every stored row (`total`) plus the index-visible subset.
     *
     * Telescope clears `should_display_on_index` on earlier occurrences of a
     * repeated exception family, so the visible count is what listings and
     * the derived scans see while the total still counts every occurrence.
     *
     * @return array{total: array<string, int>, visible: array<string, int>}
     */
    protected function countsByType(string $lowerBound, string $upperBound, ?int $maxSequence = null): array
    {
        $total = DB::connection($this->getTelescopeConnection())
            ->table('telescope_entries')
            ->where('created_at', '>=', $lowerBound)
            ->where('created_at', '<=', $upperBound)
            ->when($maxSequence !== null, fn($query) => $query->where('sequence', '<=', $maxSequence))
            ->groupBy('type')
            ->selectRaw('type, COUNT(*) as total')
            ->pluck('total', 'type')
            ->map(fn($total): int => (int) $total)
            ->all();

        $visible = $this->indexVisibleCounts($lowerBound, $upperBound, $maxSequence);
        foreach ($total as $type => $count) {
            $visible[$type] ??= 0;
        }

        return ['total' => $total, 'visible' => $visible];
    }

    /**
     * Index-visible counts (`should_display_on_index = true`) for the window
     * and sequence snapshot, optionally limited to specific entry types.
     *
     * @param  array<int, string>|null  $types
     * @return array<string, int>
     */
    protected function indexVisibleCounts(string $lowerBound, string $upperBound, ?int $maxSequence = null, ?array $types = null): array
    {
        $query = DB::connection($this->getTelescopeConnection())
            ->table('telescope_entries')
            ->where('created_at', '>=', $lowerBound)
            ->where('created_at', '<=', $upperBound)
            ->where('should_display_on_index', true)
            ->when($maxSequence !== null, fn($query) => $query->where('sequence', '<=', $maxSequence));

        if ($types !== null) {
            $query->whereIn('type', $types);
        }

        return $query->groupBy('type')
            ->selectRaw('type, COUNT(*) as total')
            ->pluck('total', 'type')
            ->map(fn($total): int => (int) $total)
            ->all();
    }

    /**
     * Content-derived numbers scan the entry stream like the list tools do,
     * stopping at actual exhaustion or the trait's page safety cap. The
     * filter collects only aggregates and returns false, so matches stay empty
     * and the scan never retains EntryResults (full request/exception payloads)
     * in memory.
     */
    protected function derive(EntriesRepository $repository, string $type, $since, $until, Request $request, ?callable $filter = null, ?int $startBefore = null): array
    {
        // $limit is unused by the bounded reader; $allowEarlyStop is false so
        // out-of-order buffered writes cannot cause a premature `complete=true`.
        return $this->readEntriesInTimeRange(
            $repository,
            $type,
            $request,
            1,
            $filter ?? fn(): bool => false,
            $since,
            $until,
            self::SCAN_PAGE_SIZE,
            null,
            false,
            $startBefore
        );
    }

    protected function render($since, $until, array $counts, array $topExceptions, int $totalExceptions, array $scans, ?array $slowest, int $failedJobs): Response
    {
        $formatBound = fn(CarbonInterface $value): string => (int) $value->format('u') > 0
            ? $value->format('Y-m-d H:i:s.u')
            : DateFormatter::format($value);
        $sinceFormatted = $formatBound($since);
        $untilFormatted = $formatBound($until);

        $derived = [];
        $scanTypes = ['exceptions' => EntryType::EXCEPTION, 'requests' => EntryType::REQUEST, 'jobs' => EntryType::JOB];
        foreach ($scans as $key => $scan) {
            $expected = (int) ($counts['visible'][$scanTypes[$key]] ?? 0);
            $covered = (int) ($scan['in_window'] ?? 0);
            $complete = $covered === $expected || ($scan['verified'] && $scan['exhausted'] && $covered >= $expected);
            $derived[$key] = ['expected' => $expected, 'covered' => $covered, 'complete' => $complete, 'verified' => $scan['verified']];
        }

        $output = "Telescope Overview:\n\n";
        $output .= "Window: {$sinceFormatted} → {$untilFormatted}\n\n";

        $output .= "Counts (exact SQL):\n";
        if ($counts['total'] === []) {
            $output .= "- No entries in the window.\n";
        } else {
            $ordered = $counts['total'];
            arsort($ordered);
            foreach ($ordered as $type => $total) {
                $visible = $counts['visible'][$type] ?? 0;
                $line = "- {$type}: {$total}";
                if ($type === EntryType::EXCEPTION || $visible !== $total) {
                    $line .= " ({$visible} index-visible)";
                }
                $output .= $line . "\n";
            }
        }
        $output .= "\nCounts are exact SQL rows; index-visible entries (should_display_on_index = true) match Telescope listings and the derived scans (earlier occurrences of a repeated exception family can be hidden from the index).\n";

        if ($topExceptions !== []) {
            $output .= "\nTop exception classes ({$totalExceptions} index-visible in window):\n";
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

        if ($failedJobs > 0) {
            $output .= "\nFailed jobs (queued in window): {$failedJobs}\n";
        }

        $incomplete = array_filter($derived, fn(array $scan): bool => ! $scan['complete']);
        if ($incomplete !== []) {
            $scanLimit = self::MAX_TIME_RANGE_PAGES * self::SCAN_PAGE_SIZE;
            $summary = implode(', ', array_map(function (string $key, array $scan) use ($scans): string {
                if ($scan['covered'] < $scan['expected']) {
                    $part = "{$key}: {$scan['covered']} of {$scan['expected']} in-window entries covered";
                } else {
                    $part = "{$key}: {$scans[$key]['read']} entries scanned";
                }

                return $scans[$key]['verified'] ? $part : $part . ' (raw-page probe unverified)';
            }, array_keys($incomplete), $incomplete));
            $output .= "\nNote: the derived numbers above are partial — the scan did not cover the window completely ({$summary}). "
                . "The scan reads up to {$scanLimit} newest entries per type regardless of the window, so narrowing since/until alone cannot recover entries past the cap; "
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
            'counts' => (object) $counts['total'],
            'counts_index_visible' => (object) $counts['visible'],
            'exceptions_index_visible_total' => $totalExceptions,
            'top_exceptions' => (object) $topExceptions,
            'derived_from' => [
                'exceptions_scanned' => $scans['exceptions']['read'],
                'exceptions_in_window' => $derived['exceptions']['covered'],
                'exceptions_verified' => $derived['exceptions']['verified'],
                'exceptions_complete' => $derived['exceptions']['complete'],
                'requests_scanned' => $scans['requests']['read'],
                'requests_in_window' => $derived['requests']['covered'],
                'requests_verified' => $derived['requests']['verified'],
                'requests_complete' => $derived['requests']['complete'],
                'jobs_scanned' => $scans['jobs']['read'],
                'jobs_in_window' => $derived['jobs']['covered'],
                'jobs_verified' => $derived['jobs']['verified'],
                'jobs_complete' => $derived['jobs']['complete'],
            ],
            'slowest_request' => $slowest,
            'failed_jobs' => $failedJobs,
        ];

        return Response::text($output . "\n\n--- JSON Data ---\n" . json_encode($json, JSON_PRETTY_PRINT));
    }
}
