<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools\Traits;

use Laravel\Mcp\Request;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;

/**
 * Trait for list tools that filter a window of the latest 100 entries.
 *
 * Adds Telescope's own `before` cursor, the sequence number the dashboard
 * sends for "Load older entries", so a filtered search can page back.
 */
trait PagingSupport
{
    /**
     * Read only entries recorded before the `before` sequence number, if given.
     *
     * Telescope treats a cursor of 0 as no cursor, so anything below 1 becomes 1
     * and reads nothing, rather than the latest entries.
     */
    protected function applyBefore(EntryQueryOptions $options, Request $request): void
    {
        if ($request->get('before') !== null) {
            $options->beforeSequence(max(1, $request->integer('before')));
        }
    }

    /**
     * Say where a filtered search can carry on from when it read a full window of 100.
     *
     * @param  iterable<object>  $entries  The entries the search read, newest first
     */
    protected function carryOnNote(iterable $entries, string $noun, bool $filtered): string
    {
        $entries = collect($entries);
        $oldest = $entries->last();

        if (! $filtered || $entries->count() < 100 || ($oldest->sequence ?? null) === null) {
            return '';
        }

        return "\nSearched 100 {$noun}, back to " . DateFormatter::format($oldest->createdAt)
            . ". Pass before: {$oldest->sequence} to search further back.\n";
    }
}
