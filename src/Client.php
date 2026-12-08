<?php

declare(strict_types=1);

namespace HubSpot;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Each;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use HubSpot\Api\AutomationApi;
use HubSpot\Api\CmsApi;
use HubSpot\Api\CommerceApi;
use HubSpot\Api\ConversationsApi;
use HubSpot\Api\CrmApi;
use HubSpot\Api\EventsApi;
use HubSpot\Api\MarketingApi;
use HubSpot\Api\SettingsApi;
use HubSpot\Contracts\AuthProvider;
use HubSpot\Contracts\RefreshableAuth;
use HubSpot\Exceptions\ApiException;
use HubSpot\Exceptions\ConnectionException;
use HubSpot\Middleware\RetryMiddleware;
use HubSpot\Resources\AccountInfo;
use HubSpot\Resources\Files;
use HubSpot\Resources\Scheduler;
use HubSpot\Support\TransferLogger;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The HTTP data-plane transport: attaches the bearer token, retries transient
 * failures, maps error responses to typed exceptions, and returns plain decoded
 * arrays. Resources own their own paths (including the date-based version
 * segment); this class only knows how to send a request and read the response.
 */
final class Client
{
    /**
     * Default date-based version for the CRM/account/CMS families. Not global:
     * OAuth uses OAuthClient::DEFAULT_VERSION and Marketing Forms 2027-03-beta,
     * each set on its own resource, because HubSpot versions API families
     * independently.
     */
    public const DEFAULT_VERSION = '2026-09';

    public const SDK_VERSION = '0.3.4'; // x-release-please-version

    /**
     * Guzzle config every HubSpot client starts from. Guzzle's own default is no
     * timeout at all, so a hung connection would block a worker forever; a
     * per-request 'timeout' option still overrides these.
     */
    public const HTTP_DEFAULTS = [
        'base_uri' => 'https://api.hubapi.com',
        'connect_timeout' => 10,
        'timeout' => 60,
        'headers' => ['User-Agent' => 'pravnyadv-hubspot-php/'.self::SDK_VERSION],
    ];

    private readonly ClientInterface $http;

    /** @var array<string, mixed> */
    private array $context;

    /**
     * @param  array<string, mixed>  $context  added to every log line and exception, e.g. ['request_id' => ..., 'portal_id' => ...]
     * @param  array<int|string, callable>  $middleware  Guzzle middleware for the default stack (string keys name them)
     */
    public function __construct(
        private readonly AuthProvider $auth,
        ?ClientInterface $http = null,
        private readonly string $version = self::DEFAULT_VERSION,
        int $maxRetries = 3,
        private readonly ResponseFormat $responseFormat = ResponseFormat::Object,
        array $context = [],
        private readonly ?LoggerInterface $logger = null,
        array $middleware = [],
    ) {
        if ($http !== null && $middleware !== []) {
            throw new InvalidArgumentException('Pass either middleware or a custom http client; push the middleware onto your own client\'s handler stack instead.');
        }

        $this->context = $context;
        $this->http = $http ?? self::defaultHttpClient($maxRetries, $middleware);
    }

    /**
     * @param  array<int|string, callable>  $middleware
     * @param  array<string, mixed>  $config  Guzzle config over HTTP_DEFAULTS, e.g. ['timeout' => 600] for large uploads
     */
    public static function defaultHttpClient(int $maxRetries = 3, array $middleware = [], array $config = []): GuzzleClient
    {
        $stack = HandlerStack::create();
        $stack->push(RetryMiddleware::create($maxRetries));

        // Inside the retry middleware, so each runs once per attempt: a rate
        // limiter counts every request HubSpot actually receives.
        foreach ($middleware as $name => $fn) {
            $stack->push($fn, is_string($name) ? $name : '');
        }

        $config['headers'] = ($config['headers'] ?? []) + self::HTTP_DEFAULTS['headers'];

        return new GuzzleClient($config + self::HTTP_DEFAULTS + [
            'handler' => $stack,
            // Errors are mapped to typed exceptions in send(), after the retry
            // middleware has inspected the response status, so Guzzle must not
            // throw on 4xx/5xx itself.
            'http_errors' => false,
        ]);
    }

    public function version(): string
    {
        return $this->version;
    }

    /**
     * A copy whose logs and exceptions also carry $context (e.g. a job's ids),
     * sharing this client's auth and HTTP connection.
     *
     * @param  array<string, mixed>  $context
     */
    public function withContext(array $context): self
    {
        $clone = clone $this;
        $clone->context = $context + $this->context;

        return $clone;
    }

    public function __clone()
    {
        // Resource groups hold the client that built them, so a copy builds its own.
        $this->crm = $this->cms = $this->marketing = $this->commerce = null;
        $this->events = $this->settings = $this->automation = $this->conversations = null;
    }

    /**
     * Send a request and return the raw PSR-7 response. The escape hatch for
     * non-JSON endpoints (e.g. CMS source-code file downloads) — unlike request(),
     * this does not default the Accept header to application/json, since some
     * endpoints reject that (HubSpot's Source Code download 406s on it).
     *
     * @param  array<string, mixed>  $options  Guzzle request options.
     */
    public function send(string $method, string $path, array $options = []): ResponseInterface
    {
        return $this->sendAsync($method, $path, $options)->wait();
    }

    /**
     * Async counterpart of send(): returns a promise that resolves to the raw
     * response, or rejects with the same typed exceptions as send(). Use with
     * GuzzleHttp\Promise\Utils::all()/settle() (or Pool) to fan out concurrent
     * requests, e.g. several timeline batches at once.
     *
     * A 401 on a refreshable auth (OAuth) refreshes the token and replays the
     * request once: HubSpot did not process it, so any method is safe to replay.
     *
     * @param  array<string, mixed>  $options  Guzzle request options.
     */
    public function sendAsync(string $method, string $path, array $options = []): PromiseInterface
    {
        return $this->attempt($method, $path, $options, mayReplay: $this->auth instanceof RefreshableAuth);
    }

    /** @param  array<string, mixed>  $options */
    private function attempt(string $method, string $path, array $options, bool $mayReplay): PromiseInterface
    {
        $token = $this->auth->accessToken();
        $settle = function (ResponseInterface $response) use ($method, $path, $options, $mayReplay, $token): ResponseInterface|PromiseInterface {
            if ($mayReplay && $response->getStatusCode() === 401 && self::rewindBodies($options)) {
                assert($this->auth instanceof RefreshableAuth);
                $this->auth->refreshRejected($token);

                return $this->attempt($method, $path, $options, mayReplay: false);
            }

            return $this->ensureSuccessful($response, $method, $path);
        };

        return $this->http->requestAsync($method, ltrim($path, '/'), $this->prepareOptions($options, $token))->then(
            $settle,
            // Only a caller-supplied client with http_errors on rejects with a response.
            fn (Throwable $reason) => $reason instanceof BadResponseException
                ? $settle($reason->getResponse())
                : throw $this->mapFailure($reason, $method, $path),
        );
    }

    /**
     * Rewind every body stream so a replay resends the full payload; false when
     * one cannot be rewound, since replaying it would send a truncated body.
     *
     * @param  array<string, mixed>  $options
     */
    private static function rewindBodies(array $options): bool
    {
        $multipart = is_array($options['multipart'] ?? null) ? array_column($options['multipart'], 'contents') : [];
        foreach ([$options['body'] ?? null, ...$multipart] as $body) {
            if (is_resource($body)) {
                $body = Utils::streamFor($body);
            }
            if ($body instanceof StreamInterface) {
                if (! $body->isSeekable()) {
                    return false;
                }
                $body->rewind();
            }
        }

        return true;
    }

    public function responseFormat(): ResponseFormat
    {
        return $this->responseFormat;
    }

    /**
     * Async counterpart of request(): resolves to the decoded body.
     *
     * @param  array<string, mixed>  $options  Guzzle request options.
     */
    public function requestAsync(string $method, string $path, array $options = [], ?ResponseFormat $format = null): PromiseInterface
    {
        $options['headers']['Accept'] ??= 'application/json';
        $format ??= $this->responseFormat;

        return $this->sendAsync($method, $path, $options)
            ->then(fn (ResponseInterface $response): array|object => $this->decode($response, $format));
    }

    /**
     * Run promise-returning callables with capped concurrency, collecting every
     * outcome keyed by the input key. A fulfilled entry is the resolved value; a
     * rejected one is the caught Throwable, so per-request results can be
     * inspected (like Utils::settle, but bounded so a large fan-out does not
     * open hundreds of connections at once).
     *
     * @param  iterable<int|string, callable(): PromiseInterface>  $thunks
     * @return array<int|string, mixed>
     */
    public function pool(iterable $thunks, int $concurrency = 5): array
    {
        $results = [];

        Each::ofLimit(
            (static function () use ($thunks): \Generator {
                foreach ($thunks as $key => $thunk) {
                    yield $key => $thunk();
                }
            })(),
            $concurrency,
            static function (mixed $value, int|string $key) use (&$results): void {
                $results[$key] = $value;
            },
            static function (mixed $reason, int|string $key) use (&$results): void {
                $results[$key] = $reason;
            },
        )->wait();

        return $results;
    }

    /**
     * Send a request and return HubSpot's decoded JSON body, as an associative
     * array or a stdClass tree per the client's response format (override it for
     * this one call with $format).
     *
     * @param  array<string, mixed>  $options  Guzzle request options.
     * @return array<mixed>|object
     */
    public function request(string $method, string $path, array $options = [], ?ResponseFormat $format = null): array|object
    {
        $options['headers']['Accept'] ??= 'application/json';

        return $this->decode($this->send($method, $path, $options), $format ?? $this->responseFormat);
    }

    // Resources are grouped by HubSpot product area. Each group owns its own
    // resource classes; this client only knows the groups. The per-resource
    // version override lives on each group's factory, e.g.
    // $client->crm()->owners('2026-03'). Group objects are stateless and reused.

    private ?CrmApi $crm = null;

    private ?CmsApi $cms = null;

    private ?MarketingApi $marketing = null;

    private ?CommerceApi $commerce = null;

    private ?EventsApi $events = null;

    private ?SettingsApi $settings = null;

    private ?AutomationApi $automation = null;

    private ?ConversationsApi $conversations = null;

    public function crm(): CrmApi
    {
        return $this->crm ??= new CrmApi($this);
    }

    public function cms(): CmsApi
    {
        return $this->cms ??= new CmsApi($this);
    }

    public function marketing(): MarketingApi
    {
        return $this->marketing ??= new MarketingApi($this);
    }

    public function commerce(): CommerceApi
    {
        return $this->commerce ??= new CommerceApi($this);
    }

    public function events(): EventsApi
    {
        return $this->events ??= new EventsApi($this);
    }

    public function settings(): SettingsApi
    {
        return $this->settings ??= new SettingsApi($this);
    }

    public function automation(): AutomationApi
    {
        return $this->automation ??= new AutomationApi($this);
    }

    public function conversations(): ConversationsApi
    {
        return $this->conversations ??= new ConversationsApi($this);
    }

    // Single-endpoint areas HubSpot does not group; the resource is returned
    // directly, e.g. $client->account()->details(), with the same version override.

    public function account(?string $version = null): AccountInfo
    {
        return new AccountInfo($this, $version);
    }

    public function files(?string $version = null): Files
    {
        return new Files($this, $version);
    }

    public function scheduler(?string $version = null): Scheduler
    {
        return new Scheduler($this, $version);
    }

    /**
     * Attach auth and normalise options for both sync and async paths. Does not
     * default Accept — request()/requestAsync() do that themselves, since send()/
     * sendAsync() are the non-JSON escape hatch (see send()'s docblock).
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function prepareOptions(array $options, string $token): array
    {
        $options['headers']['Authorization'] = 'Bearer '.$token;

        // HubSpot expects boolean query params as true/false, not PHP's default 1/0.
        if (isset($options['query']) && is_array($options['query'])) {
            $options['query'] = array_map(
                static fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : $value,
                $options['query'],
            );
        }

        // on_stats fires once per attempt, retries included, with timing.
        if ($this->logger !== null) {
            $callerStats = $options['on_stats'] ?? null;
            $options['on_stats'] = function (TransferStats $stats) use ($callerStats): void {
                TransferLogger::log($this->logger, $this->context, $stats);
                if (is_callable($callerStats)) {
                    $callerStats($stats);
                }
            };
        }

        return $options;
    }

    private function ensureSuccessful(ResponseInterface $response, string $method, string $path): ResponseInterface
    {
        if ($response->getStatusCode() >= 400) {
            throw $this->mapError($response, $method, $path);
        }

        return $response;
    }

    private function mapError(ResponseInterface $response, string $method, string $path): ApiException
    {
        return ApiException::fromResponse(
            $response->getStatusCode(),
            (string) $response->getBody(),
            TransferLogger::requestContext($this->context, $method, $path, $response),
            ($ms = RetryMiddleware::retryAfterMs($response)) === null ? null : intdiv($ms + 999, 1000),
        );
    }

    /**
     * Guzzle's own exceptions become ours. Anything else (e.g. an app
     * middleware's rate-limit exception) passes through untouched.
     */
    private function mapFailure(Throwable $e, string $method, string $path): Throwable
    {
        if ($e instanceof GuzzleException) {
            return new ConnectionException(0, null, 'HubSpot request failed: '.$e->getMessage(), TransferLogger::requestContext($this->context, $method, $path), $e);
        }

        return $e;
    }

    /** @return array<mixed>|object */
    private function decode(ResponseInterface $response, ResponseFormat $format): array|object
    {
        $body = (string) $response->getBody();

        return $body === '' ? $format->empty() : $format->decode($body);
    }
}
