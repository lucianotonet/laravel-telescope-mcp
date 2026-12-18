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
     * caller did not ask for one. A non-numeric `user` fails loudly instead of
     * silently matching nothing.
     */
    protected function userTag(Request $request): ?string
    {
        $user = $request->get('user');

        if ($user === null || $user === '') {
            return null;
        }

        if (! ctype_digit((string) $user)) {
            throw new \InvalidArgumentException('user must be the authenticated user ID, e.g. user: 7.');
        }

        return 'Auth:' . $user;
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
}
