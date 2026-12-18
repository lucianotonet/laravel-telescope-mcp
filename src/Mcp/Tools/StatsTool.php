<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools;

use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\BatchQuerySupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\TimeRangeSupport;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;

/**
 * Tool that aggregates Telescope entries into hourly or daily counts.
 *
 * An exact SQL GROUP BY over a created_at range — the range filter uses the
 * created_at index and the grouping aggregates the filtered rows, so counts
 * are not memory-sampled.
 */
class StatsTool extends Tool
{
    use BatchQuerySupport;
    use TimeRangeSupport;

    protected string $name = 'stats';
    protected string $title = 'Telescope Stats';
    protected string $description = 'Aggregates Telescope entries into hourly or daily counts per entry type, for trend analysis.';

    /** Window spans that keep one aggregation bounded. */
    protected const MAX_HOUR_WINDOW_DAYS = 31;
    protected const MAX_DAY_WINDOW_DAYS = 366;

    public function handle(Request $request, $repository = null): Response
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

            $groupBy = (string) $request->string('group_by', 'hour');
            if (! in_array($groupBy, ['hour', 'day'], true)) {
                return Response::error("Error: group_by must be 'hour' or 'day'.");
            }

            if ($this->windowCrossesFallbackHour($since, $until)) {
                return Response::error('Error: window overlaps a daylight-saving fallback hour in the application timezone and cannot be represented against stored timestamps; narrow since/until.');
            }

            $maxDays = $groupBy === 'day' ? self::MAX_DAY_WINDOW_DAYS : self::MAX_HOUR_WINDOW_DAYS;
            if ($until->gt($since->copy()->addDays($maxDays))) {
                return Response::error("Error: window too large for {$groupBy} buckets (max {$maxDays} days); narrow since/until.");
            }

            $type = $request->get('type');
            if ($type !== null && ! is_string($type)) {
                return Response::error('Error: type must be a string.');
            }

            return $this->render($request, $since, $until, $groupBy, $type);
        } catch (\Throwable $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'group_by' => $schema->string()->enum(['hour', 'day'])->default('hour')->description('Bucket size for the counts'),
            'type' => $schema->string()->description('Count only this entry type (e.g. exception, request, query). Omit for all types'),
            'since' => $schema->string()->description('Start of the window (anything Carbon can parse, e.g. "2026-02-24 15:00:00" or "-24 hours"). Defaults to 24 hours ago; max span is 31 days for hourly buckets and 366 days for daily buckets'),
            'until' => $schema->string()->description('End of the window. Defaults to now; windows overlapping a daylight-saving fallback hour in the app timezone are rejected'),
        ];
    }

    protected function render(Request $request, $since, $until, string $groupBy, ?string $type): Response
    {
        $connection = $this->getTelescopeConnection();
        $bucketExpression = $this->bucketExpression($connection, $groupBy);

        // Stored timestamps have whole-second precision: a fractional lower
        // bound rounds up to the next second (so an entry in the preceding
        // second is excluded), while a fractional upper bound floors and
        // keeps whole-second bounds inclusive.
        $lowerBound = $since->format('Y-m-d H:i:s');
        if ((int) $since->format('u') > 0) {
            $lowerBound = $since->copy()->startOfSecond()->addSecond()->format('Y-m-d H:i:s');
        }
        $upperBound = $until->format('Y-m-d H:i:s');

        $query = DB::connection($connection)->table('telescope_entries')
            ->selectRaw("{$bucketExpression} as bucket, type, COUNT(*) as total")
            ->where('created_at', '>=', $lowerBound)
            ->where('created_at', '<=', $upperBound)
            // Same filter the repository applies to listings without a
            // tag/batch/family filter (EntryModel::filter), so counts match a
            // drill-down. Telescope sets this flag false on older occurrences
            // of a repeated exception family, so those collapse into the
            // latest occurrence and older buckets can undercount them.
            ->where('should_display_on_index', true);

        if ($type !== null && $type !== '') {
            $query->where('type', $type);
        }

        $rows = $query->groupByRaw("{$bucketExpression}, type")
            ->orderByRaw("{$bucketExpression} desc")
            ->orderBy('type')
            ->get();

        $buckets = [];
        foreach ($rows as $row) {
            $bucket = $row->bucket;
            $buckets[$bucket] ??= ['bucket' => $bucket, 'total' => 0, 'types' => (object) []];
            $buckets[$bucket]['total'] += (int) $row->total;
            $buckets[$bucket]['types']->{$row->type} = (int) $row->total;
        }

        $buckets = array_values($buckets);
        $label = $groupBy === 'day' ? 'daily' : 'hourly';
        $scope = $type !== null && $type !== '' ? "type: {$type}" : 'all types';

        $timezone = $since->getTimezone()->getName();
        $formatBound = fn(Carbon $value): string => (int) $value->format('u') > 0
            ? $value->format('Y-m-d H:i:s.u')
            : DateFormatter::format($value);
        $sinceDisplay = $formatBound($since);
        $untilDisplay = $formatBound($until);

        $output = "Telescope Entry Counts ({$label}, {$scope}):\n\n";
        $output .= "Window: {$sinceDisplay} → {$untilDisplay} ({$timezone})\n";
        $output .= "Exact SQL aggregation over the entries table.\n";
        $output .= "Counts only entries Telescope keeps on its index (should_display_on_index); repeated exceptions collapse into their latest occurrence, so older buckets may undercount them.\n\n";

        if ($buckets === []) {
            $output .= "No entries found in the window.\n";
        } else {
            $output .= sprintf("%-20s %-8s %s\n", 'Bucket', 'Entries', 'Detail');
            $output .= str_repeat('-', 80) . "\n";

            foreach ($buckets as $bucket) {
                $detail = collect((array) $bucket['types'])
                    ->map(fn(int $count, string $type) => "{$type} {$count}")
                    ->implode(', ');
                $output .= sprintf("%-20s %-8d %s\n", $bucket['bucket'], $bucket['total'], $detail);
            }
        }

        $json = [
            'window' => [
                'since' => $sinceDisplay,
                'until' => $untilDisplay,
                'timezone' => $timezone,
            ],
            'group_by' => $groupBy,
            'type' => $type !== null && $type !== '' ? $type : null,
            'buckets' => array_map(function (array $bucket) {
                return [
                    'bucket' => $bucket['bucket'],
                    'total' => $bucket['total'],
                    'types' => (object) $bucket['types'],
                ];
            }, $buckets),
        ];

        return Response::text($output . "\n\n--- JSON Data ---\n" . json_encode($json, JSON_PRETTY_PRINT));
    }

    /**
     * Telescope stores `created_at` as naive wall-clock strings in the app
     * timezone. A daylight-saving fallback repeats a local hour, so a SQL
     * range over wall-clock strings can invert or match the wrong occurrence;
     * reject any window overlapping that repeated hour.
     */
    protected function windowCrossesFallbackHour(Carbon $since, Carbon $until): bool
    {
        $localSince = $since->format('Y-m-d H:i:s');
        $localUntil = $until->format('Y-m-d H:i:s');

        if ($localSince > $localUntil) {
            return true;
        }

        try {
            $transitions = $since->getTimezone()->getTransitions(
                $since->getTimestamp() - 86400,
                $until->getTimestamp() + 86400
            );
        } catch (\Throwable $e) {
            return false;
        }

        if (! is_array($transitions) || count($transitions) < 2) {
            return false;
        }

        for ($i = 1; $i < count($transitions); $i++) {
            $oldOffset = $transitions[$i - 1]['offset'];
            $newOffset = $transitions[$i]['offset'];

            if ($newOffset >= $oldOffset) {
                continue;
            }

            // At a fallback, local wall-clock time is repeated between the
            // post-transition wall time and the pre-transition wall time.
            $repeatedStart = gmdate('Y-m-d H:i:s', $transitions[$i]['ts'] + $newOffset);
            $repeatedEnd = gmdate('Y-m-d H:i:s', $transitions[$i]['ts'] + $oldOffset);

            if ($localSince < $repeatedEnd && $localUntil >= $repeatedStart) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bucketing truncates created_at as ISO text. The expression is
     * driver-specific because the column is text in SQLite, DATETIME in MySQL
     * (implicitly cast by SUBSTR) and a timestamp type in Postgres/SQL Server.
     */
    protected function bucketExpression(string $connection, string $groupBy): string
    {
        $length = $groupBy === 'day' ? 10 : 13;
        $driver = DB::connection($connection)->getDriverName();

        return match ($driver) {
            // to_char honours the ISO pattern regardless of the session DateStyle.
            'pgsql' => $groupBy === 'day'
                ? "to_char(created_at, 'YYYY-MM-DD')"
                : "to_char(created_at, 'YYYY-MM-DD HH24')",
            // CONVERT style 120 is ISO (`yyyy-mm-dd hh:mi:ss`); a plain cast
            // to VARCHAR uses the locale style (e.g. `Dec 18 2026 ...`).
            'sqlsrv' => "CONVERT(VARCHAR({$length}), created_at, 120)",
            default => "SUBSTR(created_at, 1, {$length})",
        };
    }
}
