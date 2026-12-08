---
name: hubspot-php
description: Rules for writing or reviewing PHP code that calls HubSpot through the pravnyadv/hubspot-php SDK (namespace HubSpot\, HubSpot::withAccessToken, HubSpot::withOAuth, $client->crm()->contacts()). Covers client setup, date-versioned paths, objects vs arrays, get vs find, typed exceptions, built-in retries, pagination, search, batch limits, OAuth token persistence, webhooks and tests. Use it for any HubSpot integration code in a project whose composer.json requires pravnyadv/hubspot-php. Not for HubSpot's official hubspot/api-client SDK, which has a different API.
license: MIT
---

# pravnyadv/hubspot-php

A framework-free PHP 8.3+ client for HubSpot's date-versioned APIs (`/crm/objects/2026-09/...`, not `/crm/v3/...`). Read this before writing HubSpot code with it. The source is the final word: when a method or argument is not shown here, read `vendor/pravnyadv/hubspot-php/src/` instead of guessing.

## Do not confuse it with the official SDK

`hubspot/api-client` (classes like `HubSpot\Factory`, `HubSpot\Client\Crm\Contacts\Model\SimplePublicObjectInput`) is a different package. None of its classes, models or `->getCrm()->getContacts()->getBasicApi()` chains exist here. If a project has both, keep each call site on one of them.

## Client

```php
use HubSpot\HubSpot;

$client = HubSpot::withAccessToken($token);                       // private app / static token
$client = HubSpot::withOAuth($oauthAuth);                         // OAuth, see below
$client = HubSpot::withAccessToken($token, logger: $logger, context: ['portal_id' => $portalId]);
```

- One client per portal and token. Build it once and reuse it; it is safe to share across calls.
- `$client->withContext(['job_id' => $id])` gives a copy whose logs and exceptions carry those ids.
- Responses are `stdClass` objects by default (`$contact->properties->email`). For arrays pass `responseFormat: ResponseFormat::Assoc` (`$contact['properties']['email']`). Pick one per codebase and do not mix.
- Every resource method returns HubSpot's decoded JSON. There are no model classes: read HubSpot's field names (`id`, `properties`, `results`, `paging`).

## Finding the right method

Resources hang off product groups: `crm()`, `cms()`, `marketing()`, `commerce()`, `automation()`, `conversations()`, `events()`, `settings()`, plus `files()`, `account()`, `scheduler()`. Each group's methods are in `vendor/pravnyadv/hubspot-php/src/Api/<Group>Api.php`; open the resource class it returns for the calls.

- Standard CRM objects: `crm()->contacts()`, `companies()`, `deals()`, `tickets()`, `leads()`, `calls()`, `emails()`, `meetings()`, `notes()`, `tasks()`, `products()`, `lineItems()`, `quotes()`. Any other or custom type: `crm()->objects('p_my_object')` or `crm()->objects('2-12345')`.
- No typed method? Use `$client->request('GET', '/crm/objects/2026-09/tickets/456')`. Take the path from `vendor/pravnyadv/hubspot-php/docs/verified-paths.md`, which lists every path this SDK was verified against. Never write a `/v1/`, `/v3/` or `/v4/` path: those are HubSpot's legacy URLs.
- A different API version for one family: pass it to the factory, `crm()->lists('2026-03')`. Do not change it globally.

## CRM records

```php
$contacts = $client->crm()->contacts();

$contacts->create(['email' => 'jane@example.com', 'firstname' => 'Jane']);   // properties only, no {"properties": ...} wrapper
$contacts->update($id, ['lifecyclestage' => 'customer']);
$contacts->get($id, ['email', 'firstname']);                                  // throws NotFoundException on 404
$contacts->find('jane@example.com', ['email'], idProperty: 'email');         // null when missing
$contacts->archive($id);
```

- Use `find()` when "not there" is a normal outcome, `get()` when it is a bug. `find()` still throws on everything except a 404.
- Ask for the properties you read. HubSpot returns only a default few otherwise.
- `get()`/`find()` take `idProperty:` to look up by any unique property without a search call.

### Batch

`batchCreate`, `batchRead`, `batchUpdate`, `batchUpsert`, `batchArchive` take the list of inputs; the SDK wraps them in `{"inputs": [...]}`.

```php
$contacts->batchUpsert([
    ['id' => 'jane@example.com', 'idProperty' => 'email', 'properties' => ['firstname' => 'Jane']],
]);
```

HubSpot accepts at most 100 inputs per batch call and the SDK does not split them. Chunk first: `foreach (array_chunk($inputs, 100) as $chunk) { ... }`. Prefer `batchUpsert` with an `idProperty` for syncs, since a retried or repeated run then cannot create duplicates.

A batch can partly fail without an exception: HubSpot answers `207` with the rows that worked in `results` and the rest in `errors` (with `numErrors`). Check it on every batch call:

```php
$result = $contacts->batchUpsert($chunk);
foreach ($result->errors ?? [] as $error) {
    $logger->warning('HubSpot batch row failed', ['message' => $error->message, 'category' => $error->category, 'context' => $error->context]);
}
```

Paths follow the resource: `batchUpsert` on contacts posts to `/crm/objects/2026-09/contacts/batch/upsert`.

### Search and iterating every record

CRM object resources have no `list()` or `all()`. Search, and walk the cursor with `Paginator`:

```php
use HubSpot\Pagination\Paginator;
use HubSpot\Search\SearchRequest;

$request = SearchRequest::create()
    ->where('lifecyclestage', 'EQ', 'customer')
    ->properties(['email', 'firstname'])
    ->limit(200);

$rows = Paginator::make(fn (?string $after) => $contacts->search(
    ($after === null ? $request : (clone $request)->after($after))->toArray(),
));

foreach ($rows as $contact) { /* one record per iteration: $contact->id, $contact->properties->email */ }
```

A `Paginator` is lazy: it fetches the next page only when the loop reaches it, and yields records, not pages. `->all()` collects everything into an array.

- Search returns at most 200 per page and 10,000 results in total. For more, split the query (for example by `createdate` ranges) or use `crm()->exports()`.
- Search results lag writes by a few seconds. Do not create a record and search for it straight away; keep the id the create returned.
- Resources that do list (owners, lists memberships, CMS, and others) expose `all()`, which returns a lazy `Paginator`. Prefer it over a manual `after` loop.

## Errors

Every failed request throws a subclass of `HubSpot\Exceptions\ApiException`:

| Status | Exception | Useful extra |
|---|---|---|
| 400, 422 | `ValidationException` | `$e->error?->errors` per field |
| 401 | `AuthenticationException` | also a failed OAuth refresh |
| 403 | `ForbiddenException` | `$e->missingScopes()` |
| 404 | `NotFoundException` | |
| 409 | `ConflictException` | `$e->existingId()` |
| 429 | `RateLimitException` | `$e->retryAfter` (seconds or null) |
| 5xx | `ServerException` | |
| no response | `ConnectionException` | DNS, refused, timeout; status 0 |

All carry `$e->status`, `$e->body`, `$e->error` (HubSpot's parsed error with `correlationId`, or null when the body was not a HubSpot error, e.g. an HTML 502) and `$e->context()`.

- Catch only what you handle. Never `catch (ApiException) { return null; }`: it turns an outage or rate limit into "not found" and the caller then does the wrong thing quietly.
- Create-or-update: catch `ConflictException` and update `$e->existingId()`, or use `batchUpsert`.
- In a queue job, catch `RateLimitException` and release or re-queue the job after `$e->retryAfter ?? 10` seconds. Do not `sleep()` in a loop. By the time it reaches you the client has already used its own retries.
- `ServerException` and `ConnectionException` are transient: let the queue retry the job. `ValidationException`, `ForbiddenException`, `NotFoundException` and an `AuthenticationException` from a failed refresh will fail the same way again: fail the job (Laravel `$this->fail($e)`) instead of burning retries, and surface it.

## Retries and timeouts are built in

Do not wrap calls in your own retry loop. The client already retries a 429 on any method, and a 5xx or dropped connection on GET/PUT/DELETE only, with jittered backoff and `Retry-After`. A POST or PATCH is never retried after a 5xx because HubSpot may have applied it; design writes to be safe to run again (upsert by `idProperty`). A `Retry-After` over 30 seconds (a daily limit) is not waited out: the `RateLimitException` reaches you at once.

Requests time out after 60 seconds (10 to connect). For large file uploads build the client with a longer one:

```php
use HubSpot\Client;
use HubSpot\Auth\AccessTokenAuth;

$client = new Client(new AccessTokenAuth($token), Client::defaultHttpClient(config: ['timeout' => 600]));
```

For a shared rate limiter, pass Guzzle middleware: `HubSpot::withAccessToken($token, middleware: ['limiter' => $mw])`. It runs once per attempt, retries included.

## Concurrency

```php
$results = $client->pool(
    array_map(fn (array $batch) => fn () => $client->crm()->timeline()->createBatchAsync($batch), $batches),
    concurrency: 5,
);
```

`pool()` returns every outcome keyed like the input: a value, or the `Throwable` for that request. Check each entry. `request()` has `requestAsync()`. Keep concurrency low (5 is a safe start): HubSpot's per-app rate limits are shared by every worker on the portal.

## OAuth

```php
use HubSpot\Auth\OAuthAuth;
use HubSpot\Auth\TokenSet;

$oauth  = HubSpot::oauth();
$url    = $oauth->authorizationUrl($clientId, $redirectUri, ['crm.objects.contacts.read']);
$tokens = $oauth->exchangeAuthorizationCode($clientId, $clientSecret, $code, $redirectUri);   // TokenSet

$auth = (new OAuthAuth($oauth, $clientId, $clientSecret, $tokens))
    ->onTokenRefreshed(fn (TokenSet $t) => $repo->save($portalId, $t));
$client = HubSpot::withOAuth($auth);
```

- The access token refreshes itself before it expires, and once more on a 401. Persist every refreshed `TokenSet` (`accessToken`, `refreshToken`, `expiresAt`), or the next process starts from a dead token.
- Several workers on one portal: implement `HubSpot\Auth\TokenStore` and pass it as `OAuthAuth`'s `store:` argument instead of the callback, so only one worker refreshes and the rest reuse its token. The SDK reloads from the store inside the lock and skips the refresh when another worker already did it; the store only stores.

```php
use HubSpot\Auth\TokenSet;
use HubSpot\Auth\TokenStore;

final class DbTokenStore implements TokenStore
{
    public function __construct(private int $portalId) {}

    public function load(): ?TokenSet   // null keeps the tokens OAuthAuth already holds
    {
        $row = DB::table('hubspot_tokens')->where('portal_id', $this->portalId)->first();

        return $row ? new TokenSet($row->access_token, $row->refresh_token, new DateTimeImmutable($row->expires_at)) : null;
    }

    public function save(TokenSet $tokens): void
    {
        DB::table('hubspot_tokens')->where('portal_id', $this->portalId)->update([
            'access_token' => $tokens->accessToken,
            'refresh_token' => $tokens->refreshToken,
            'expires_at' => $tokens->expiresAt->format('Y-m-d H:i:s'),
        ]);
    }

    public function lock(callable $refresh): mixed
    {
        return Cache::lock("hubspot-refresh:{$this->portalId}", 30)->block(30, $refresh);
    }
}

$store = new DbTokenStore($portalId);
$auth  = new OAuthAuth(HubSpot::oauth(), $clientId, $clientSecret, $store->load(), store: $store);
```

- `TokenSet` is `new TokenSet(string $accessToken, ?string $refreshToken, DateTimeImmutable $expiresAt)`, with the same public readonly properties.
- `HubSpot::withOAuth($auth, ...)` takes the same named options as `withAccessToken` (`responseFormat`, `context`, `logger`, `middleware`, `maxRetries`).
- Never log or return tokens. The SDK's own logs leave them out.

## Webhooks

```php
$valid = HubSpot::webhooks($clientSecret)->isValidV3(
    $request->getMethod(),
    $request->fullUrl(),                       // the full URL HubSpot called, with query string
    $request->getContent(),                    // the raw body, before any JSON decoding
    $request->header('X-HubSpot-Signature-v3'),
    $request->header('X-HubSpot-Request-Timestamp'),
);
```

Reject the request when it returns false. Timestamps more than 5 minutes off in either direction fail, which blocks replays. Behind a proxy make sure the URL is the public one HubSpot signed.

## Tests

Do not hit HubSpot from tests. Build the `Client` in one place the app owns (a container binding or a small factory) and have code receive it, so a test can swap in one backed by a Guzzle `MockHandler` and assert on the request it sent:

```php
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use HubSpot\Auth\AccessTokenAuth;
use HubSpot\Client;

$mock   = new MockHandler([new Response(200, [], '{"id":"1","properties":{}}')]);
$client = new Client(new AccessTokenAuth('test'), new Guzzle([
    'base_uri' => 'https://api.hubapi.com',
    'handler' => HandlerStack::create($mock),
    'http_errors' => false,
]));

$client->crm()->contacts()->get('1');
$mock->getLastRequest()->getUri()->getPath();   // /crm/objects/2026-09/contacts/1
```

Keep `'http_errors' => false`, as the default client does, so errors map to the typed exceptions above. A client you pass in has no retry middleware, so a queued 429 or 500 fails at once, which is what a test wants.
