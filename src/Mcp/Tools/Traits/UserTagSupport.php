<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools\Traits;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Filter list tools by the authenticated user.
 *
 * Telescope tags every entry recorded under an authenticated session with
 * `Auth:{id}` (IncomingEntry::user()), and `telescope_entries_tags` is indexed
 * on `tag`, so narrowing a list through that tag is both cheap and faithful to
 * what the dashboard search does.
 */
trait UserTagSupport
{
    /**
     * The `Auth:{id}` tag for the request's `user` parameter, or null when the
     * caller did not ask for one. `getAuthIdentifier()` can be a number, a
     * UUID or a ULID depending on the app's user model, so the value goes to
     * the query as a binding; only obvious garbage is refused.
     */
    protected function userTag(Request $request): ?string
    {
        $user = $request->get('user');

        if ($user === null || $user === '') {
            return null;
        }

        if (! is_scalar($user) || is_bool($user) || ! preg_match('/^[\w.\-]{1,64}$/', (string) $user)) {
            throw new \InvalidArgumentException('user must be the authenticated user ID (a number, UUID or ULID), e.g. user: 7.');
        }

        $id = (string) $user;

        // Telescope stores the tag as `Auth:` . getAuthIdentifier(); a numeric
        // string like "007" must normalise to the canonical "7", while UUIDs
        // and ULIDs may legitimately start with zeros and go as-is.
        if (ctype_digit($id)) {
            $id = ltrim($id, '0') === '' ? '0' : ltrim($id, '0');
        }

        return 'Auth:' . $id;
    }

    /** Whether the request carries a `user` the caller intends to use. */
    protected function hasUserTag(Request $request): bool
    {
        return in_array($request->get('user'), [null, ''], true) === false;
    }

    /**
     * Refuse a user filter on a lookup that lists one entry's data or one
     * request's batch, which does not page the global entry stream.
     */
    protected function refuseUserTagWith(Request $request, string $parameter): ?Response
    {
        if (! $this->hasUserTag($request)) {
            return null;
        }

        return Response::error("Error: user can't be combined with {$parameter}.");
    }

    /**
     * The empty result message for a list narrowed by the user tag: with three
     * possible reasons for an empty result (the user did nothing, the tag was
     * never recorded, or the ID is wrong), the response should say which tag
     * was searched.
     */
    protected function emptyForUserMessage(string $noun, string $userTag): string
    {
        return "No {$noun} found for user " . substr($userTag, strlen('Auth:')) . " (tag {$userTag}). "
            . "Telescope only records the {$userTag} tag on entries made while the default guard had a user — "
            . 'background work or other guards may be left out.';
    }

    /**
     * A one-line reminder of the active filter, shown on every result of a
     * user-narrowed listing (matched, summary or zero-match alike), plus the
     * cross-tool hint the issue asks for.
     */
    protected function userFilterNote(string $userTag): string
    {
        return "\nFiltered by user " . substr($userTag, strlen('Auth:')) . " (tag {$userTag}) — the same user filter works on requests, exceptions, queries, logs and http-client.\n";
    }
}
