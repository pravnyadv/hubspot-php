<?php

declare(strict_types=1);

namespace HubSpot\Contracts;

/** Auth whose token can be renewed, so a 401 is worth one refresh and replay. */
interface RefreshableAuth extends AuthProvider
{
    /**
     * HubSpot rejected $accessToken: refresh unless the current token is already
     * a different one (another request or worker refreshed it first).
     */
    public function refreshRejected(string $accessToken): void;
}
