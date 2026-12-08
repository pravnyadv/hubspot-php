<?php

declare(strict_types=1);

namespace HubSpot\Auth;

use HubSpot\Contracts\RefreshableAuth;
use HubSpot\Exceptions\AuthenticationException;

final class OAuthAuth implements RefreshableAuth
{
    private ?\Closure $onRefreshed = null;

    /**
     * @param  ?TokenStore  $store  shared by every worker on this portal: refreshes run under its
     *                              lock and are saved there, so workers do not all refresh at once
     */
    public function __construct(
        private readonly OAuthClient $oauth,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private TokenSet $tokens,
        private readonly ?TokenStore $store = null,
    ) {}

    public function accessToken(): string
    {
        if ($this->tokens->isExpired()) {
            $this->refreshIf(static fn (TokenSet $current): bool => $current->isExpired());
        }

        return $this->tokens->accessToken;
    }

    public function refreshRejected(string $accessToken): void
    {
        $this->refreshIf(static fn (TokenSet $current): bool => $current->accessToken === $accessToken);
    }

    // Registers a callback invoked after every successful token refresh.
    // Without a TokenStore the app must persist the new TokenSet here.
    public function onTokenRefreshed(callable $callback): self
    {
        $this->onRefreshed = $callback(...);

        return $this;
    }

    public function tokens(): TokenSet
    {
        return $this->tokens;
    }

    /**
     * Refresh when $stale still holds for the newest tokens: another worker may
     * have refreshed while this one waited for the lock.
     *
     * @param  callable(TokenSet): bool  $stale
     */
    private function refreshIf(callable $stale): void
    {
        $refresh = function () use ($stale): void {
            $this->tokens = $this->store?->load() ?? $this->tokens;
            if (! $stale($this->tokens)) {
                return;
            }
            if ($this->tokens->refreshToken === null) {
                throw new AuthenticationException(0, null, 'Cannot refresh: no refresh token');
            }
            $this->tokens = $this->oauth->refresh($this->clientId, $this->clientSecret, $this->tokens->refreshToken);
            $this->store?->save($this->tokens);
            if ($this->onRefreshed !== null) {
                ($this->onRefreshed)($this->tokens);
            }
        };

        $this->store === null ? $refresh() : $this->store->lock($refresh);
    }
}
