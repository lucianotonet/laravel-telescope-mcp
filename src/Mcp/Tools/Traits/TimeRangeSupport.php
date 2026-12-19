<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools\Traits;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Storage\DatabaseEntriesRepository;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;

/**
 * Read Telescope entries inside an explicit time window.
 *
 * `before` pages backwards through Telescope's own cursor; `since`/`until`
 * bound the window with dates parsed by Carbon. A bounded search reads several
 * windows when needed (a filter can leave a page with no matches) and stops
 * when it runs out of entries, reads a page entirely older than `since`, or
 * hits the page safety cap.
 *
 * Telescope orders entries by sequence, not by recorded time, and buffered
 * writes from concurrent requests can put an older date before a newer one,
 * so one out-of-window entry never ends the scan by itself.
 */
trait TimeRangeSupport
{
    /** Keep a bounded search from walking the whole entries table. */
    protected const MAX_TIME_RANGE_PAGES = 50;

    /**
     * Resolve the `since`/`until` parameters of a request.
     *
     * @return array{0: Carbon|null, 1: Carbon|null}
     */
    protected function timeRange(Request $request): array
    {
        $since = $this->parseTimeBoundary($request->get('since'));
        $until = $this->parseTimeBoundary($request->get('until'));

        if ($since !== null && $until !== null && $since->gt($until)) {
            throw new \InvalidArgumentException('since must be earlier than or equal to until.');
        }

        return [$since, $until];
    }

    /** Whether the request carries a `since`/`until` the caller intends to use. */
    protected function hasTimeBoundary(Request $request): bool
    {
        return in_array($request->get('since'), [null, ''], true) === false
            || in_array($request->get('until'), [null, ''], true) === false;
    }

    /**
     * Accept anything Carbon accepts: ISO-8601, "2026-02-24 15:30:00",
     * "today", "-24 hours", "now - 1 day" and so on.
     */
    protected function parseTimeBoundary(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new \InvalidArgumentException('since and until must be date strings.');
        }

        try {
            // Telescope stores `created_at` strings in the app timezone.
            // Parse naive strings in it (even when PHP's default timezone
            // differs), honour an explicit offset/timezone in the input, and
            // convert to the app timezone so the bound names the intended
            // instant rather than its local wall-clock string.
            $timezone = config('app.timezone', 'UTC');

            return Carbon::parse($value, $timezone)->setTimezone($timezone);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(
                "Invalid time value '{$value}'. Use a date Carbon can parse, e.g. '2026-02-24 15:30:00' or '-24 hours'."
            );
        }
    }

    /**
     * Refuse a time window on a lookup that lists one entry's data, which does
     * not page through the global entry stream.
     */
    protected function refuseTimeRangeWith(Request $request, string $parameter): ?Response
    {
        if (! $this->hasTimeBoundary($request)) {
            return null;
        }

        return Response::error("Error: since/until can't be combined with {$parameter}.");
    }

    /**
     * Read a time window, newest first, keeping entries $filter accepts.
     *
     * @param  (callable(object): bool)|null  $filter
     * @return array{matches: array<int, object>, read: int, in_window: int, pages: int, last: object|null, exhausted: bool, verified: bool, empty: bool}
     */
    protected function readEntriesInTimeRange(
        EntriesRepository $repository,
        string $type,
        Request $request,
        int $limit,
        ?callable $filter,
        ?CarbonInterface $since,
        ?CarbonInterface $until,
        int $window = 100,
        ?string $tag = null,
        bool $allowEarlyStop = true,
        ?int $startBefore = null
    ): array {
        $matches = [];
        $seen = [];
        $read = 0;
        $inWindow = 0;
        $pages = 0;
        $last = null;
        $exhausted = false;
        $verified = true;
        $before = $request->get('before') !== null
            ? max(1, $request->integer('before'))
            : $startBefore;

        do {
            $options = (new EntryQueryOptions())->limit($window);
            if ($before !== null) {
                $options->beforeSequence($before);
            }
            if ($tag !== null) {
                $options->tag($tag);
            }

            $results = $repository->get($type, $options);
            $entries = collect($results);

            // Telescope's DatabaseEntriesRepository limits the SQL page to
            // `window` rows and then rejects rows whose content is not an
            // array, so a full raw page can come back shorter (or empty).
            // Ask the raw table how many rows the page really had before
            // treating a short collection as the end of the stream.
            $rawPage = $entries->count() < $window
                ? $this->rawPageInfo($repository, $type, $window, $before, $tag)
                : null;
            if ($rawPage === null && $entries->count() < $window && $repository instanceof DatabaseEntriesRepository) {
                $verified = false;
            }
            $rawCount = $rawPage['count'] ?? null;
            $rawLastSequence = $rawPage['lastSequence'] ?? null;

            if ($entries->isEmpty() && ($rawCount === null || $rawCount < $window)) {
                $exhausted = true;
                break;
            }

            if ($entries->isEmpty() && $rawLastSequence === null) {
                $exhausted = true;
                break;
            }

            $pages++;
            $read += $entries->count();
            if ($entries->isNotEmpty()) {
                $last = $entries->last();
            }
            $dated = 0;
            $older = 0;

            foreach ($entries as $entry) {
                $seenKey = $entry->sequence ?? ($entry->id ?? null);
                if ($seenKey !== null) {
                    if (isset($seen[$seenKey])) {
                        continue;
                    }
                    $seen[$seenKey] = true;
                }

                $at = $this->entryDate($entry);

                // Entries with no recorded time cannot be placed in a window.
                if ($at === null) {
                    continue;
                }

                $dated++;

                if ($until !== null && $at->gt($until)) {
                    continue;
                }

                // One entry older than `since` does not end the scan: sequence
                // order is not strictly chronological, so a later page can
                // still hold in-window entries.
                if ($since !== null && $at->lt($since)) {
                    $older++;
                    continue;
                }

                $inWindow++;

                if ($filter !== null && ! $filter($entry)) {
                    continue;
                }

                $matches[] = $entry;
            }

            // A page that is entirely older than `since` says the window is
            // behind us — but only without a tag filter. The tag filter runs
            // in SQL and removes untagged entries from the page, which breaks
            // the sequence≈chronology assumption (an interloping untagged
            // entry can hide a tagged one on a later page), so a tagged scan
            // walks until the entries run out or the cap stops it.
            if ($allowEarlyStop && $tag === null && $since !== null && $dated > 0 && $older === $dated) {
                $exhausted = true;
                break;
            }

            $pageSize = $rawCount ?? $entries->count();
            if ($pageSize < $window) {
                $exhausted = true;
                break;
            }

            if ($pages >= self::MAX_TIME_RANGE_PAGES) {
                break;
            }

            $before = $rawLastSequence ?? ($entries->last()?->sequence ?? null);
            if ($before === null) {
                $exhausted = true;
            }
        } while (! $exhausted);

        return [
            'matches' => $matches,
            'read' => $read,
            'in_window' => $inWindow,
            'pages' => $pages,
            'last' => $last,
            'exhausted' => $exhausted,
            'verified' => $verified,
            'empty' => $read === 0,
        ];
    }

    /**
     * Raw page size and oldest sequence for Telescope's database repository,
     * which can return fewer rows than it read from SQL after rejecting
     * non-array content. Returns null for other repositories (including test
     * doubles), where the returned collection size is all that is known.
     *
     * @return array{count: int, lastSequence: int|null}|null
     */
    protected function rawPageInfo(EntriesRepository $repository, string $type, int $window, ?int $before, ?string $tag): ?array
    {
        if (! $repository instanceof DatabaseEntriesRepository) {
            return null;
        }

        try {
            $connection = config('telescope.storage.database.connection', config('database.default'));
            $query = DB::connection($connection)
                ->table('telescope_entries')
                ->where('type', $type)
                ->when($before !== null, fn($query) => $query->where('sequence', '<', $before));

            if ($tag === null) {
                $query->where('should_display_on_index', true);
            } else {
                $tags = collect(explode(',', $tag))
                    ->map(fn($tag) => trim($tag))
                    ->filter()
                    ->values()
                    ->all();

                if ($tags !== []) {
                    $query->whereIn('uuid', function ($query) use ($tags) {
                        $query->select('entry_uuid')->from('telescope_entries_tags')
                            ->whereIn('entry_uuid', function ($query) use ($tags) {
                                $query->select('entry_uuid')->from('telescope_entries_tags')->whereIn('tag', $tags);
                            });
                    });
                }
            }

            $sequences = $query->orderByDesc('sequence')->limit($window)->pluck('sequence');

            return [
                'count' => $sequences->count(),
                'lastSequence' => $sequences->last() === null ? null : (int) $sequences->last(),
            ];
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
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
     * instant — return 'boundary' so the caller gets an error. When the window
     * completely spans the repeated hour, every entry in both occurrences is
     * safely included — return 'spanned' so hourly output can note the merge.
     *
     * @return 'none'|'spanned'|'boundary'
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

        $spanned = false;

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

            $inRepeated = fn(string $value): bool => $value >= $repeatedStart && $value < $repeatedEnd;

            if ($inRepeated($localSince) || $inRepeated($upperBound)) {
                return 'boundary';
            }

            if ($localSince < $repeatedStart && $upperBound >= $repeatedEnd) {
                $spanned = true;
            }
        }

        return $spanned ? 'spanned' : 'none';
    }

    /** The recorded time of an entry, normalised to Carbon. */
    protected function entryDate(object $entry): ?Carbon
    {
        $createdAt = $entry->createdAt ?? null;

        if ($createdAt instanceof CarbonInterface) {
            return Carbon::instance($createdAt);
        }

        if ($createdAt instanceof \DateTimeInterface) {
            return Carbon::instance($createdAt);
        }

        if (is_string($createdAt) && trim($createdAt) !== '') {
            try {
                return Carbon::parse($createdAt);
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * Say how far a bounded search got. When matches were cut by `limit`, the
     * cursor resumes after the last one shown; otherwise, when the scan did
     * not reach `since`, it continues from the last entry read.
     *
     * @param  array{matches: array<int, object>, read: int, pages: int, last: object|null, exhausted: bool}  $read
     */
    protected function timeRangeNote(array $read, int $limit, string $noun): string
    {
        if ($read['read'] === 0) {
            return '';
        }

        $shown = min($limit, count($read['matches']));

        if ($shown > 0 && count($read['matches']) > $limit) {
            $from = $read['matches'][$limit - 1];
            $note = "\nShowing the first {$limit} of " . count($read['matches']) . " matching {$noun}, back to "
                . DateFormatter::format($from->createdAt ?? null) . '.';
            $sequence = $from->sequence ?? null;
        } else {
            $note = "\nSearched {$read['read']} {$noun} across {$read['pages']} page(s), back to "
                . DateFormatter::format($read['last']?->createdAt ?? null) . '.';
            $sequence = $read['exhausted'] ? null : ($read['last']?->sequence ?? null);
        }

        return $sequence === null
            ? $note . "\n"
            : $note . " Pass before: {$sequence} to search further back.\n";
    }
}
