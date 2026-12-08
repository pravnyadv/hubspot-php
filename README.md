# HubSpot PHP SDK for Dated APIs

[![Tests](https://github.com/pravnyadv/hubspot-php/actions/workflows/tests.yml/badge.svg)](https://github.com/pravnyadv/hubspot-php/actions/workflows/tests.yml)
[![Latest Version](https://img.shields.io/packagist/v/pravnyadv/hubspot-php.svg)](https://packagist.org/packages/pravnyadv/hubspot-php)
[![PHP Version](https://img.shields.io/packagist/php-v/pravnyadv/hubspot-php.svg)](https://packagist.org/packages/pravnyadv/hubspot-php)
[![License](https://img.shields.io/github/license/pravnyadv/hubspot-php.svg)](LICENSE)

A framework-free PHP SDK for the HubSpot CRM and dated API versions, including `2026-09` and later. Install it with Composer as [`pravnyadv/hubspot-php`](https://packagist.org/packages/pravnyadv/hubspot-php).

We built this framework-free HubSpot PHP SDK for teams adopting HubSpot's date-versioned APIs. CRM, account, and CMS resources default to `2026-09`, with per-family version pinning. It also includes OAuth refresh, retries, cursor pagination, typed exceptions, webhook verification, async requests, and plain object or array responses. Endpoint paths are mapped from HubSpot's OpenAPI catalog.

Responses are plain `stdClass` objects by default, with associative arrays available when preferred. The client is framework-free and supports PHP 8.3+, Guzzle 7 or 8, and per-family API version pinning.

## Install

```bash
composer require pravnyadv/hubspot-php
```

PHP 8.3+, Guzzle 7 or 8.

### For AI coding agents

The package ships a short [Agent Skill](plugins/hubspot-php/skills/hubspot-php/SKILL.md) that stops Claude Code, Codex and other skill-aware agents from writing HubSpot's official SDK calls here, and sends them to this README and the source before they write code.

Claude Code:

```bash
/plugin marketplace add pravnyadv/claude-plugins
/plugin install hubspot-php@pravnyadv
```

Codex, or any agent that reads `.agents/skills` or `.claude/skills`: link the copy inside `vendor/`, which always matches the SDK version you have installed.

```bash
mkdir -p .agents/skills
ln -s ../../vendor/pravnyadv/hubspot-php/plugins/hubspot-php/skills/hubspot-php .agents/skills/hubspot-php
```

## Usage

```php
use HubSpot\HubSpot;

$client  = HubSpot::withAccessToken('pat-na1-...');
$contact = $client->crm()->contacts()->get('123', ['email']);
echo $contact->properties->email;
```

Resources are grouped by product area:

```php
$client->crm()->objects('contacts')   // generic, any object type incl. custom p_*
$client->crm()->contacts() / deals() / tickets() / lists() / owners() / properties()
      ->associations() / pipelines() / schemas() / timeline() / imports() / exports() / users()
$client->cms()->pages() / sourceCode() / blogPosts() / hubdb() / domains() / urlRedirects()
$client->marketing()->forms() / emails() / campaigns() / subscriptions()
$client->commerce()->paymentLinks() / priceBooks()
$client->automation()->flows() / sequences() / actions()
$client->conversations()->inbox() / customChannels() / visitorIdentification()
$client->events()  $client->settings()  $client->files()  $client->account()  $client->scheduler()
```

Anything without a typed method is still reachable: `$client->request('GET', '/crm/objects/2026-09/tickets/456')`.

### Records that may not exist

`get()` throws `NotFoundException` on a 404. `find()` returns null instead, and still throws on every other failure, so a rate limit or outage never looks like a missing record.

```php
$contact = $client->crm()->contacts()->find('jane@example.com', ['email'], idProperty: 'email');
```

### Pagination

```php
foreach ($client->crm()->owners()->all() as $owner) {   // walks the `after` cursor
    echo $owner->id, PHP_EOL;
}
```

### Arrays instead of objects

```php
use HubSpot\ResponseFormat;

$client = HubSpot::withAccessToken('pat-na1-...', responseFormat: ResponseFormat::Assoc);
// now $contact['properties']['email']
```

### Pin one family to a different version

```php
$client->crm()->lists('2026-03')->get('789');   // just lists; everything else stays on 2026-09
```

### Search builder

```php
use HubSpot\Search\SearchRequest;

$request = SearchRequest::create()
    ->where('email', 'HAS_PROPERTY')
    ->where('lastname', 'EQ', 'Doe')
    ->limit(50);

$client->crm()->contacts()->search($request->toArray());
```

### OAuth

Auto-refreshes; you persist each refreshed token via the callback.

```php
use HubSpot\HubSpot;
use HubSpot\Auth\OAuthAuth;
use HubSpot\Auth\TokenSet;

$oauth  = HubSpot::oauth();
$url    = $oauth->authorizationUrl($clientId, $redirect, ['crm.objects.contacts.read']);
$tokens = $oauth->exchangeAuthorizationCode($clientId, $secret, $_GET['code'], $redirect);

$auth = (new OAuthAuth($oauth, $clientId, $secret, $tokens))
    ->onTokenRefreshed(fn (TokenSet $t) => $db->save($t->accessToken, $t->refreshToken, $t->expiresAt));

$client = HubSpot::withOAuth($auth);
```

If HubSpot answers 401 (token revoked or expired early), the client refreshes once and replays the request.

With several workers on one portal, pass a `TokenStore` (load, save, lock) as the fifth argument instead of the callback: a refresh then runs under your lock, and the workers that waited reuse the stored token rather than each refreshing.

### Webhooks

```php
$ok = HubSpot::webhooks($clientSecret)->isValidV3($method, $url, $rawBody, $signature, $timestamp);
```

A timestamp more than 5 minutes off, in either direction, fails.

### Concurrency

```php
use GuzzleHttp\Promise\Utils;

$results = Utils::settle([
    $client->crm()->timeline()->createBatchAsync($batchA),
    $client->crm()->timeline()->createBatchAsync($batchB),
])->wait();

// or capped, for a large fan-out:
$results = $client->pool(
    array_map(fn ($b) => fn () => $client->crm()->timeline()->createBatchAsync($b), $batches),
    concurrency: 5,
);
```

## Errors

Every failed request throws an `ApiException` subclass picked by status, so you catch what you actually handle:

| Status | Exception | Extra |
|---|---|---|
| 400, 422 | `ValidationException` | |
| 401 | `AuthenticationException` | also OAuth refresh failures |
| 403 | `ForbiddenException` | `->missingScopes()` |
| 404 | `NotFoundException` | |
| 409 | `ConflictException` | `->existingId()` |
| 429 | `RateLimitException` | `->retryAfter` |
| 5xx | `ServerException` | |
| none | `ConnectionException` | DNS, timeout; status 0 |

Each one has `->status`, `->body`, and `->error`: HubSpot's error body parsed into a `HubSpotError` (`category`, `subCategory`, `correlationId`, `context`, `errors`), the same shape across every API. `getMessage()` is HubSpot's own message, with the first field error pulled out of validation failures.

Transient failures retry with jittered exponential backoff, honoring `Retry-After`. A 429 retries on any method; a 5xx or dropped connection only on idempotent methods (never a POST/PATCH), so a create is never duplicated. A `Retry-After` longer than 30 seconds (a daily limit) is not waited out: the `RateLimitException` surfaces at once. Tune with `maxRetries` (`0` turns it off), or build your own stack with `RetryMiddleware::create($maxRetries, $baseDelayMs, $maxDelayMs)`.

Requests time out after 60 seconds (10 to connect) and send a `pravnyadv-hubspot-php/<version>` User-Agent. For large uploads, raise the timeout on the client: `new Client($auth, Client::defaultHttpClient(config: ['timeout' => 600]))`.

### Handling failures

The client throws on failure; it never returns null or false instead. Catch only what you can act on, and let the rest reach your job or error handler, where a retry is usually right.

```php
// A record that may not exist needs no try/catch.
$contact = $client->crm()->contacts()->find($id);

// A failure you can act on: catch just that one.
try {
    $client->crm()->contacts()->create(['email' => $email]);
} catch (ConflictException $e) {
    $client->crm()->contacts()->update($e->existingId() ?? throw $e, $properties);
}
```

Avoid `catch (ApiException) { return null; }`. It turns a rate limit or an outage into "not found", and whatever acts on that null then does the wrong thing quietly. In a queue job, catch `RateLimitException` and re-queue it after `->retryAfter` seconds.

## Gotchas

HubSpot rules the code cannot show you, and the mistakes they cause.

- This is not HubSpot's official `hubspot/api-client`. Both use the `HubSpot\` namespace, but `HubSpot\Factory`, `getCrm()->getContacts()->getBasicApi()` and its model classes do not exist here.
- HubSpot takes at most 100 inputs per batch call. The SDK splits a larger list into calls of 100 and merges their `results` and `errors` into one response. Remove repeated ids first, since one repeat fails its whole call.
- A batch can partly fail without an exception. HubSpot answers `207` with the rows that worked in `results` and the rest in `errors`, so check `$result->errors` after every batch call. When a later call of a split batch fails outright, its inputs come back as one `errors` row with category `CHUNK_FAILED` (inputs under `context.inputs`), so the ids already written are not lost. Only a failing first call throws.
- For syncs, prefer an upsert keyed by a unique property. Running it again cannot create duplicates:

```php
$result = $client->crm()->contacts()->upsert([
    ['email' => 'ada@example.com', 'firstname' => 'Ada'],
    ['email' => 'alan@example.com', 'firstname' => 'Alan'],
], by: 'email');
```

`batchUpsert()` still takes HubSpot's raw `{id, idProperty, properties}` inputs.
- The client retries a 429 on any method, but a 5xx only on GET, PUT and DELETE. A POST that hit a 5xx may or may not have been applied, so make writes safe to repeat.
- Worth retrying later: `RateLimitException` (after `retryAfter`), `ServerException`, `ConnectionException`. Not worth it: `ValidationException`, `ForbiddenException`, `NotFoundException`, and an `AuthenticationException` from a failed refresh. Fail the job instead.
- Search returns at most 200 records per page and stops at 10,000. Its results also lag writes by a few seconds, so keep the id a create returned instead of searching for it.
- CRM objects have no `all()`. To walk every matching record, past the 10,000 cap, page by `hs_object_id`:

```php
$lastId = '0';
do {
    $page = $client->crm()->contacts()->search(SearchRequest::create()
        ->where('lifecyclestage', 'EQ', 'customer')
        ->where('hs_object_id', 'GT', $lastId)
        ->sort('hs_object_id', 'ASCENDING')
        ->properties(['email'])
        ->limit(200)
        ->toArray());

    foreach ($page->results as $contact) {
        // ...
        $lastId = $contact->id;
    }
} while (count($page->results) === 200);
```

- With several workers on one OAuth portal, pass a `TokenStore` (see [OAuth](#oauth)) so only one of them refreshes the token.

## Logging and context

Pass any PSR-3 logger and whatever ids you trace by. Every attempt is logged once (debug on success, info on a 4xx, warning on a 429, 5xx or dropped connection) with method, path, status, duration and HubSpot's correlation id. Bodies, query strings and the token are never logged, though a path can hold an id you looked up by, such as an email with `idProperty: 'email'`.

```php
$client = HubSpot::withAccessToken($token, logger: $logger, context: ['portal_id' => $portalId]);

$job = $client->withContext(['request_id' => $requestId]);   // a copy for one job
```

The same context is on every exception through `$e->context()`, which Laravel merges into the log entry when it reports the exception.

## Middleware

Guzzle middleware added here runs once per attempt, inside the retries, so a rate limiter counts every request HubSpot receives. Exceptions it throws reach you untouched.

```php
$client = HubSpot::withAccessToken($token, middleware: ['rate_limit' => $limiter]);
```

## Keeping paths current

Paths come from HubSpot's OpenAPI catalog, not guesswork. After a HubSpot release, run `composer refresh-specs` to regenerate `docs/verified-paths.md`, then bump `Client::DEFAULT_VERSION`. Each run also diffs request and response shapes against `docs/spec-shapes.json` and prints what changed (`~ key: -removed +added`), so a field HubSpot drops or makes required inside an existing version shows up too; commit the updated baseline with the fix.

## Development

```bash
composer test      # Pest, offline
composer analyse   # PHPStan level 6
composer lint      # Pint
```

Releases are automated via [release-please](https://github.com/googleapis/release-please).

## License

[MIT](LICENSE).
