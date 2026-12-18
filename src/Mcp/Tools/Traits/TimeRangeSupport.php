<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools\Traits;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Storage\EntryQueryOptions;

/**
 * Read Telescope entries inside an explicit time window.
 *
 * `before` pages backwards through Telescope's own cursor; `since`/`until`
 * bound the window with dates parsed by Carbon. A bounded search reads several
 * windows when needed (a filter can leave a page with no matches) and stops as
 * soon as it passes `since`, runs out of entries, or hits the page safety cap.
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
            return Carbon::parse($value);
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
        if ($request->get('since') === null && $request->get('until') === null) {
            return null;
        }

        return Response::error("Error: since/until can't be combined with {$parameter}.");
    }

    /**
     * Read a time window, newest first, keeping entries $filter accepts.
     *
     * @param  (callable(object): bool)|null  $filter
     * @return array{matches: array<int, object>, read: int, pages: int, last: object|null, exhausted: bool, empty: bool}
     */
    protected function readEntriesInTimeRange(
        EntriesRepository $repository,
        string $type,
        Request $request,
        int $limit,
        ?callable $filter,
        ?Carbon $since,
        ?Carbon $until,
        int $window = 100
    ): array {
        $matches = [];
        $read = 0;
        $pages = 0;
        $last = null;
        $exhausted = false;
        $before = $request->get('before') !== null ? max(1, $request->integer('before')) : null;

        do {
            $options = (new EntryQueryOptions())->limit($window);
            if ($before !== null) {
                $options->beforeSequence($before);
            }

            $results = $repository->get($type, $options);
            $entries = collect($results);

            if ($entries->isEmpty()) {
                $exhausted = true;
                break;
            }

            $pages++;
            $read += $entries->count();
            $last = $entries->last();

            foreach ($entries as $entry) {
                $at = $this->entryDate($entry);

                // Entries with no recorded time cannot be placed in a window.
                if ($at === null) {
                    continue;
                }

                if ($until !== null && $at->gt($until)) {
                    continue;
                }

                if ($since !== null && $at->lt($since)) {
                    $exhausted = true;
                    break;
                }

                if ($filter !== null && ! $filter($entry)) {
                    continue;
                }

                $matches[] = $entry;
            }

            if ($exhausted || $entries->count() < $window || $pages >= self::MAX_TIME_RANGE_PAGES) {
                break;
            }

            $before = $entries->last()->sequence ?? null;
            if ($before === null) {
                $exhausted = true;
            }
        } while (! $exhausted);

        return [
            'matches' => $matches,
            'read' => $read,
            'pages' => $pages,
            'last' => $last,
            'exhausted' => $exhausted,
            'empty' => $read === 0,
        ];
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
     * Say how far a bounded search got and, when it did not reach `since`,
     * which cursor to pass to continue.
     *
     * @param  array{matches: array<int, object>, read: int, pages: int, last: object|null, exhausted: bool}  $read
     */
    protected function timeRangeNote(array $read, int $limit, string $noun): string
    {
        if ($read['read'] === 0) {
            return '';
        }

        $note = count($read['matches']) > $limit
            ? "\nShowing the first {$limit} of " . count($read['matches']) . " matching {$noun}"
            : "\nSearched {$read['read']} {$noun}";

        $note .= " across {$read['pages']} page(s), back to "
            . ($read['last'] !== null ? \LucianoTonet\TelescopeMcp\Support\DateFormatter::format($read['last']->createdAt ?? null) : 'Unknown')
            . '.';

        if ($read['exhausted']) {
            return $note . "\n";
        }

        $sequence = $read['last']->sequence ?? null;

        return $sequence === null
            ? $note . "\n"
            : $note . " Pass before: {$sequence} to search further back.\n";
    }
}
