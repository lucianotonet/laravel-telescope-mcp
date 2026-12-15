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
     */
    protected function applyBefore(EntryQueryOptions $options, Request $request): void
    {
        if ($request->get('before') !== null) {
            $options->beforeSequence($request->integer('before'));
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

        if (! $filtered || $entries->count() < 100) {
            return '';
        }

        $oldest = $entries->last();

        return "\nSearched 100 {$noun}, back to " . DateFormatter::format($oldest->createdAt)
            . ". Pass before: {$oldest->sequence} to search further back.\n";
    }
}
