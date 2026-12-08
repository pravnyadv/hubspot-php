<?php

declare(strict_types=1);

namespace HubSpot\Middleware;

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Guzzle retry middleware for HubSpot's transient failures. A 429 is retried on
 * any method (rate-limited, so the request was not processed). A 5xx or dropped
 * connection is retried only on idempotent methods (GET/HEAD/PUT/DELETE), never
 * a POST or PATCH, since the write may have gone through and retrying would
 * duplicate it. Honours Retry-After, otherwise backs off exponentially.
 *
 * Works whether the client runs with http_errors on or off: it reads the status
 * from the response, or from a RequestException's response when http_errors made
 * Guzzle throw before the response reached the decider.
 */
final class RetryMiddleware
{
    /**
     * @param  int  $maxDelayMs  ceiling for any single wait, Retry-After included, so one
     *                           response cannot park a worker for minutes
     */
    public static function create(int $maxRetries = 3, int $baseDelayMs = 1000, int $maxDelayMs = 30_000): callable
    {
        return Middleware::retry(self::decider($maxRetries, $maxDelayMs), self::delay($baseDelayMs, $maxDelayMs));
    }

    private static function decider(int $maxRetries, int $maxDelayMs): callable
    {
        return static function (
            int $retries,
            RequestInterface $request,
            ?ResponseInterface $response,
            ?\Throwable $exception,
        ) use ($maxRetries, $maxDelayMs): bool {
            // A Retry-After past the cap (e.g. a daily limit) would only be rejected
            // again, so surface the RateLimitException instead of retrying early.
            if ($retries >= $maxRetries || (self::retryAfterMs($response) ?? 0) > $maxDelayMs) {
                return false;
            }

            $status = $response?->getStatusCode();
            if ($status === null && $exception instanceof BadResponseException) {
                $status = $exception->getResponse()->getStatusCode();
            }

            // 429 means HubSpot rate-limited the request without processing it,
            // so it is safe to retry on any method.
            if ($status === 429) {
                return true;
            }

            // A 5xx or a dropped connection may mean the request was actually
            // processed, so retry those only for idempotent methods, never a
            // POST or PATCH, to avoid duplicate writes.
            if (! self::isIdempotent($request->getMethod())) {
                return false;
            }

            return $exception instanceof ConnectException || ($status !== null && $status >= 500);
        };
    }

    private static function isIdempotent(string $method): bool
    {
        return in_array(strtoupper($method), ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS', 'TRACE'], true);
    }

    /**
     * Milliseconds to wait before attempt $retries (1-based): the Retry-After
     * header when HubSpot sends one, otherwise exponential backoff with full
     * jitter, so workers that failed together do not retry together, capped at
     * $maxDelayMs (the decider already refused a longer Retry-After).
     */
    private static function delay(int $baseDelayMs, int $maxDelayMs): callable
    {
        return static fn (int $retries, ?ResponseInterface $response): int => self::retryAfterMs($response)
            ?: random_int(0, (int) min($baseDelayMs * 2 ** ($retries - 1), $maxDelayMs));
    }

    /** Retry-After as delta-seconds or an HTTP-date, in milliseconds; null when absent or unusable. */
    public static function retryAfterMs(?ResponseInterface $response): ?int
    {
        $value = trim($response?->getHeaderLine('Retry-After') ?? '');
        if ($value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return max(0, (int) ceil((float) $value * 1000));
        }
        $at = strtotime($value);

        return $at === false ? null : max(0, $at - time()) * 1000;
    }
}
