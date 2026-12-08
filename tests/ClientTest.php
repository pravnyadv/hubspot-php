<?php

declare(strict_types=1);

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use HubSpot\Auth\AccessTokenAuth;
use HubSpot\Client;
use HubSpot\Exceptions\ApiException;
use HubSpot\Exceptions\AuthenticationException;
use HubSpot\Exceptions\RateLimitException;

it('attaches the bearer token and returns a decoded array', function () {
    [$client, $mock] = mockClient([jsonResponse(200, ['id' => '1', 'ok' => true])]);

    $result = $client->request('GET', '/crm/objects/2026-09/contacts/1');

    expect($result)->toBe(['id' => '1', 'ok' => true]);
    expect($mock->getLastRequest()->getHeaderLine('Authorization'))->toBe('Bearer test-token');
    expect($mock->getLastRequest()->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/1');
});

it('request() defaults Accept to application/json', function () {
    [$client, $mock] = mockClient([jsonResponse(200, ['ok' => true])]);

    $client->request('GET', '/crm/objects/2026-09/contacts/1');

    expect($mock->getLastRequest()->getHeaderLine('Accept'))->toBe('application/json');
});

it('request() respects an explicit Accept header instead of overriding it', function () {
    [$client, $mock] = mockClient([jsonResponse(200, ['ok' => true])]);

    $client->request('GET', '/crm/objects/2026-09/contacts/1', ['headers' => ['Accept' => 'text/plain']]);

    expect($mock->getLastRequest()->getHeaderLine('Accept'))->toBe('text/plain');
});

/**
 * send() must NOT default Accept to application/json: HubSpot's CMS Source Code
 * download endpoint (which send() exists for — see its docblock) 406s on that
 * header. Confirmed live against a real portal (2026-09-24).
 */
it('send() does not force an Accept header, unlike request()', function () {
    [$client, $mock] = mockClient([new Response(200, [], 'raw file contents')]);

    $body = (string) $client->send('GET', '/cms/source-code/2026-09/published/content/theme/x.html')->getBody();

    expect($body)->toBe('raw file contents');
    expect($mock->getLastRequest()->hasHeader('Accept'))->toBeFalse();
});

it('maps a 429 to a RateLimitException carrying Retry-After and status', function () {
    [$client] = mockClient([jsonResponse(429, ['message' => 'slow down'], ['Retry-After' => '7'])], maxRetries: 0);

    try {
        $client->request('GET', '/crm/owners/2026-09');
        expect(false)->toBeTrue('expected RateLimitException');
    } catch (RateLimitException $e) {
        expect($e->retryAfter)->toBe(7);
        expect($e->status)->toBe(429);
    }
});

it('extracts the first field error from a HubSpot validation message', function () {
    $body = [
        'status' => 'error',
        'message' => 'Property values were not valid: [{"isValid":false,"message":"Email is invalid","error":"INVALID_EMAIL","name":"email"}]',
        'category' => 'VALIDATION_ERROR',
    ];
    [$client] = mockClient([jsonResponse(400, $body)]);

    try {
        $client->request('POST', '/crm/objects/2026-09/contacts', ['json' => ['properties' => []]]);
        expect(false)->toBeTrue('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe('Email is invalid');
        expect($e->status)->toBe(400);
        expect($e->body)->toBe($body);
    }
});

it('retries on 500 then succeeds', function () {
    [$client, $mock] = mockClient([
        jsonResponse(500, ['message' => 'boom']),
        jsonResponse(200, ['recovered' => true]),
    ]);

    $result = $client->request('GET', '/account-info/2026-09/details');

    expect($result)->toBe(['recovered' => true]);
    expect($mock->count())->toBe(0);
});

it('gives up after exhausting retries', function () {
    [$client] = mockClient([
        jsonResponse(503),
        jsonResponse(503),
    ], maxRetries: 1);

    expect(fn () => $client->request('GET', '/account-info/2026-09/details'))
        ->toThrow(ApiException::class);
});

it('does NOT retry a POST on a 5xx, to avoid duplicate writes', function () {
    [$client, $mock] = mockClient([
        jsonResponse(500, ['message' => 'boom']),
        jsonResponse(200, ['recovered' => true]),
    ]);

    expect(fn () => $client->request('POST', '/crm/objects/2026-09/contacts', ['json' => []]))
        ->toThrow(ApiException::class);
    // The second response is untouched: the POST was not retried.
    expect($mock->count())->toBe(1);
});

it('does retry a POST on a 429, which is safe (not processed)', function () {
    [$client, $mock] = mockClient([
        jsonResponse(429, ['message' => 'slow down']),
        jsonResponse(200, ['id' => '1']),
    ]);

    $result = $client->request('POST', '/crm/objects/2026-09/contacts', ['json' => []]);

    expect($result)->toBe(['id' => '1']);
    expect($mock->count())->toBe(0);
});

it('the default http client sends connect_timeout 10, timeout 60 and the SDK User-Agent, which a per-request header overrides', function () {
    $config = Client::defaultHttpClient()->getConfig();
    expect($config['connect_timeout'])->toBe(10);
    expect($config['timeout'])->toBe(60);

    $mock = new MockHandler([jsonResponse(200), jsonResponse(200)]);
    $client = new Client(new AccessTokenAuth('t'), new GuzzleClient(Client::HTTP_DEFAULTS + ['handler' => HandlerStack::create($mock), 'http_errors' => false]));

    $client->request('GET', '/x');
    expect($mock->getLastRequest()->getHeaderLine('User-Agent'))->toBe('pravnyadv-hubspot-php/'.Client::SDK_VERSION);
    expect($mock->getLastOptions())->toMatchArray(['connect_timeout' => 10, 'timeout' => 60]);

    $client->request('GET', '/x', ['headers' => ['User-Agent' => 'my-app/1']]);
    expect($mock->getLastRequest()->getHeaderLine('User-Agent'))->toBe('my-app/1');
});

it('with OAuth, a 401 refreshes the token once and replays the request with the new bearer token', function () {
    [$auth] = oauthAuth(['new-token']);
    [$client, $mock] = mockClient([jsonResponse(401), jsonResponse(200, ['ok' => true])], auth: $auth);

    expect($client->request('GET', '/x'))->toBe(['ok' => true]);
    expect($mock->getLastRequest()->getHeaderLine('Authorization'))->toBe('Bearer new-token');
});

it('a second 401 after the replay throws AuthenticationException without refreshing again', function () {
    [$auth, $oauthMock] = oauthAuth(['new-token', 'unused-token']);
    [$client, $mock] = mockClient([jsonResponse(401), jsonResponse(401), jsonResponse(200)], auth: $auth);

    expect(fn () => $client->request('GET', '/x'))->toThrow(AuthenticationException::class);
    expect($oauthMock->count())->toBe(1);
    expect($mock->count())->toBe(1);
});

it('with a static access token, a 401 is not replayed', function () {
    [$client, $mock] = mockClient([jsonResponse(401), jsonResponse(200)]);

    expect(fn () => $client->request('GET', '/x'))->toThrow(AuthenticationException::class);
    expect($mock->count())->toBe(1);
});

it('a 401 is not replayed when the request body is a non-seekable stream', function () {
    [$auth, $oauthMock] = oauthAuth(['new-token']);
    [$client, $mock] = mockClient([jsonResponse(401), jsonResponse(200)], auth: $auth);
    $body = new NoSeekStream(Utils::streamFor('payload'));

    expect(fn () => $client->request('POST', '/x', ['body' => $body]))->toThrow(AuthenticationException::class);
    expect($mock->count())->toBe(1);
    expect($oauthMock->count())->toBe(1);
});
