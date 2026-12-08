<?php

declare(strict_types=1);

namespace HubSpot\Auth;

/**
 * Where an app keeps one portal's OAuth tokens, shared by all its workers, so
 * only one of them refreshes when the token expires and the rest pick up the
 * stored result.
 */
interface TokenStore
{
    /** The stored tokens, or null to keep the ones OAuthAuth already holds. */
    public function load(): ?TokenSet;

    public function save(TokenSet $tokens): void;

    /**
     * Run $refresh while holding a lock other workers wait on (e.g. Laravel's
     * Cache::lock(...)->block(...)), and return its result.
     *
     * @template T
     *
     * @param  callable(): T  $refresh
     * @return T
     */
    public function lock(callable $refresh): mixed;
}
