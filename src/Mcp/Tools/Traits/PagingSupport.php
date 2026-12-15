<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools\Traits;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;

/**
 * Trait for list tools that filter entries in memory.
 *
 * A filtered list reads one window of entries per call and takes Telescope's own
 * `before` cursor (the sequence number the dashboard sends for "Load older
 * entries") to carry on from where the last call stopped.
 */
trait PagingSupport
{
    /**
     * Read one window of entries, newest first, keeping those $filter accepts.
     *
     * Without a filter the window is `limit`. A $tag narrows the read to entries
     * Telescope tagged with it, for the few filters that match a recorded tag.
     * `empty` mirrors the tools' empty($entries) check.
     *
     * @param  (callable(object): bool)|null  $filter
     * @return array{matches: array<int, object>, read: int, last: object|null, full: bool, filtered: bool, empty: bool}
     */
    protected function readEntries(
        EntriesRepository $repository,
        string $type,
        Request $request,
        int $limit,
        ?callable $filter,
        int $window = 100,
        ?string $tag = null
    ): array {
        $take = $filter === null ? $limit : $window;
        $options = (new EntryQueryOptions())->limit($take);

        if ($tag !== null) {
            $options->tag($tag);
        }

        // Telescope treats a cursor of 0 as no cursor, so anything below 1 reads nothing.
        if ($request->get('before') !== null) {
            $options->beforeSequence(max(1, $request->integer('before')));
        }

        $results = $repository->get($type, $options);
        $entries = collect($results);

        return [
            'matches' => $filter === null ? $entries->values()->all() : $entries->filter($filter)->values()->all(),
            'read' => $entries->count(),
            'last' => $entries->last(),
            'full' => $entries->count() >= $take,
            'filtered' => $filter !== null || $tag !== null,
            'empty' => empty($results),
        ];
    }

    /**
     * Refuse a negative `limit`, which array_slice() would read as "all but the
     * last few matches" rather than a count.
     */
    protected function refuseNegativeLimit(Request $request): ?Response
    {
        return $request->integer('limit', 50) < 0
            ? Response::error('Error: limit must be 0 or more.')
            : null;
    }

    /**
     * Refuse `before` alongside a parameter that lists one request's entries,
     * which it doesn't page, rather than ignore it.
     */
    protected function refuseBeforeWith(Request $request, string $parameter): ?Response
    {
        return $request->get('before') !== null
            ? Response::error("Error: before can't be combined with {$parameter}.")
            : null;
    }

    /**
     * Say where to carry on from when there may be more to see: the last match
     * shown when there were more than `limit`, or else the last entry read when
     * a filter read a full window.
     *
     * @param  array{matches: array<int, object>, read: int, last: object|null, full: bool, filtered: bool}  $read
     */
    protected function carryOnNote(array $read, int $limit, string $noun): string
    {
        if ($limit <= 0) {
            return '';
        }

        if (count($read['matches']) > $limit) {
            $from = $read['matches'][$limit - 1];
            $note = "Showing the first {$limit} matching {$noun}";
        } elseif ($read['filtered'] && $read['full'] && $read['last'] !== null) {
            $from = $read['last'];
            $note = "Searched {$read['read']} {$noun}";
        } else {
            return '';
        }

        if (($from->sequence ?? null) === null) {
            return '';
        }

        return "\n{$note}, back to " . DateFormatter::format($from->createdAt)
            . ". Pass before: {$from->sequence} to search further back.\n";
    }
}
