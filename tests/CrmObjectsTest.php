<?php

declare(strict_types=1);
use GuzzleHttp\Middleware;
use HubSpot\Exceptions\ValidationException;
use HubSpot\ResponseFormat;
use HubSpot\Search\SearchRequest;

test('get fetches a contact by id with default version in path', function () {
    [$client, $mock] = mockClient([
        jsonResponse(200, ['id' => '123', 'properties' => ['firstname' => 'John']]),
    ]);

    $result = $client->crm()->objects('contacts')->get('123');

    $request = $mock->getLastRequest();
    expect($request->getMethod())->toBe('GET');
    expect($request->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/123');
    expect($result)->toBe(['id' => '123', 'properties' => ['firstname' => 'John']]);
});

test('get joins properties into a comma-separated query param', function () {
    [$client, $mock] = mockClient([
        jsonResponse(200, ['id' => '123', 'properties' => ['firstname' => 'John', 'lastname' => 'Doe']]),
    ]);

    $client->crm()->objects('contacts')->get('123', ['firstname', 'lastname']);

    $request = $mock->getLastRequest();
    parse_str($request->getUri()->getQuery(), $query);
    expect($query['properties'])->toBe('firstname,lastname');
    expect($query)->not->toHaveKey('propertiesWithHistory');
});

test('get joins propertiesWithHistory into a comma-separated query param', function () {
    [$client, $mock] = mockClient([
        jsonResponse(200, ['id' => '123']),
    ]);

    $client->crm()->objects('contacts')->get('123', [], ['createdate', 'hs_lastmodifieddate']);

    $request = $mock->getLastRequest();
    parse_str($request->getUri()->getQuery(), $query);
    expect($query['propertiesWithHistory'])->toBe('createdate,hs_lastmodifieddate');
    expect($query)->not->toHaveKey('properties');
});

test('get omits empty property arrays from query', function () {
    [$client, $mock] = mockClient([
        jsonResponse(200, ['id' => '123']),
    ]);

    $client->crm()->objects('contacts')->get('123');

    $request = $mock->getLastRequest();
    parse_str($request->getUri()->getQuery(), $query);
    expect($query)->not->toHaveKey('properties');
    expect($query)->not->toHaveKey('propertiesWithHistory');
});

test('create posts properties json body', function () {
    [$client, $mock] = mockClient([
        jsonResponse(201, ['id' => '456', 'properties' => ['email' => 'test@example.com']]),
    ]);

    $result = $client->crm()->objects('contacts')->create(['email' => 'test@example.com']);

    $request = $mock->getLastRequest();
    expect($request->getMethod())->toBe('POST');
    expect($request->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts');
    expect(json_decode((string) $request->getBody(), true))->toBe([
        'properties' => ['email' => 'test@example.com'],
    ]);
    expect($result)->toBe(['id' => '456', 'properties' => ['email' => 'test@example.com']]);
});

test('update patches properties json body to the correct path', function () {
    [$client, $mock] = mockClient([
        jsonResponse(200, ['id' => '123', 'properties' => ['firstname' => 'Jane']]),
    ]);

    $result = $client->crm()->objects('contacts')->update('123', ['firstname' => 'Jane']);

    $request = $mock->getLastRequest();
    expect($request->getMethod())->toBe('PATCH');
    expect($request->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/123');
    expect(json_decode((string) $request->getBody(), true))->toBe([
        'properties' => ['firstname' => 'Jane'],
    ]);
    expect($result)->toBe(['id' => '123', 'properties' => ['firstname' => 'Jane']]);
});

test('archive sends a DELETE to the correct path', function () {
    [$client, $mock] = mockClient([
        jsonResponse(204),
    ]);

    $client->crm()->objects('contacts')->archive('123');

    $request = $mock->getLastRequest();
    expect($request->getMethod())->toBe('DELETE');
    expect($request->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/123');
});

test('search posts the request body verbatim', function () {
    $searchRequest = [
        'filterGroups' => [
            ['filters' => [['propertyName' => 'email', 'operator' => 'EQ', 'value' => 'test@example.com']]],
        ],
        'properties' => ['email', 'firstname'],
        'limit' => 10,
    ];

    [$client, $mock] = mockClient([
        jsonResponse(200, ['total' => 1, 'results' => [['id' => '123']]]),
    ]);

    $result = $client->crm()->objects('contacts')->search($searchRequest);

    $request = $mock->getLastRequest();
    expect($request->getMethod())->toBe('POST');
    expect($request->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/search');
    expect(json_decode((string) $request->getBody(), true))->toBe($searchRequest);
    expect($result)->toBe(['total' => 1, 'results' => [['id' => '123']]]);
});

test('search() accepts a SearchRequest builder and sends the same body as toArray()', function () {
    $search = SearchRequest::create()->where('lastname', 'EQ', 'Doe')->limit(50);
    [$client, $mock] = mockClient([
        jsonResponse(200, ['total' => 0, 'results' => []]),
    ]);

    $client->crm()->contacts()->search($search);

    $request = $mock->getLastRequest();
    expect($request->getMethod())->toBe('POST');
    expect(json_decode((string) $request->getBody(), true))->toBe($search->toArray());
});

test('works with a non-standard object type in the path', function () {
    [$client, $mock] = mockClient([
        jsonResponse(200, ['id' => '789']),
    ]);

    $client->crm()->objects('deals')->get('789');

    $request = $mock->getLastRequest();
    expect($request->getUri()->getPath())->toBe('/crm/objects/2026-09/deals/789');
});

test('per-resource version override changes the date segment in the path', function () {
    [$client, $mock] = mockClient([
        jsonResponse(200, ['id' => '123']),
    ]);

    $client->crm()->objects('contacts', '2026-03')->get('123');

    $request = $mock->getLastRequest();
    expect($request->getUri()->getPath())->toBe('/crm/objects/2026-03/contacts/123');
});

test('path does not percent-encode the object type or version', function () {
    [$client, $mock] = mockClient([
        jsonResponse(200, ['id' => '1']),
    ]);

    $client->crm()->objects('contacts')->get('1');

    $path = $mock->getLastRequest()->getUri()->getPath();
    expect($path)->toBe('/crm/objects/2026-09/contacts/1');
    expect($path)->not->toContain('%');
});

it('batchRead() POSTs /batch/read with an inputs body', function () {
    [$client, $mock] = mockClient([jsonResponse(200, ['results' => [['id' => '1']]])]);

    $client->crm()->contacts()->batchRead([['id' => '1']]);

    $request = $mock->getLastRequest();
    expect($request->getMethod())->toBe('POST');
    expect($request->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/batch/read');
    expect(json_decode((string) $request->getBody(), true))->toBe(['inputs' => [['id' => '1']]]);
});

it('batch create/update/upsert/archive hit the right POST paths', function () {
    [$client, $mock] = mockClient([jsonResponse(201), jsonResponse(200), jsonResponse(200), jsonResponse(204)]);

    $client->crm()->contacts()->batchCreate([['properties' => []]]);
    expect($mock->getLastRequest()->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/batch/create');
    $client->crm()->contacts()->batchUpdate([['id' => '1']]);
    expect($mock->getLastRequest()->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/batch/update');
    $client->crm()->contacts()->batchUpsert([['id' => '1']]);
    expect($mock->getLastRequest()->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/batch/upsert');
    $client->crm()->contacts()->batchArchive([['id' => '1']]);
    expect($mock->getLastRequest()->getMethod())->toBe('POST');
    expect($mock->getLastRequest()->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/batch/archive');
});

it('merge() and gdprDelete() POST the right paths', function () {
    [$client, $mock] = mockClient([jsonResponse(200), jsonResponse(204)]);

    $client->crm()->contacts()->merge(['primaryObjectId' => '1', 'objectIdToMerge' => '2']);
    expect($mock->getLastRequest()->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/merge');
    $client->crm()->contacts()->gdprDelete(['objectId' => '1']);
    expect($mock->getLastRequest()->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/gdpr-delete');
});

it('sends a batch of more than 100 inputs as calls of at most 100 and merges the results', function () {
    $history = [];
    [$client, $mock] = mockClient([
        jsonResponse(200, ['status' => 'COMPLETE', 'results' => array_fill(0, 100, ['id' => 'a'])]),
        jsonResponse(200, ['status' => 'COMPLETE', 'results' => array_fill(0, 100, ['id' => 'b'])]),
        jsonResponse(200, ['status' => 'COMPLETE', 'results' => array_fill(0, 50, ['id' => 'c'])]),
    ], middleware: [Middleware::history($history)]);

    $result = $client->crm()->contacts()->batchCreate(array_fill(0, 250, ['properties' => []]));

    $sizes = array_map(fn ($t) => count(json_decode((string) $t['request']->getBody(), true)['inputs']), $history);
    expect($sizes)->toBe([100, 100, 50]);
    expect($result['results'])->toHaveCount(250);
    expect($result)->not->toHaveKey('errors');
});

it('merges error rows from every chunk and counts them in numErrors', function () {
    $error = ['status' => 'error', 'category' => 'VALIDATION_ERROR', 'message' => 'bad'];
    [$client] = mockClient([
        jsonResponse(207, ['results' => [['id' => '1']], 'errors' => [$error], 'numErrors' => 1]),
        jsonResponse(207, ['results' => [['id' => '2']], 'errors' => [$error, $error], 'numErrors' => 2]),
    ], maxRetries: 0);

    $result = $client->crm()->contacts()->batchCreate(array_fill(0, 150, ['properties' => []]));

    expect($result['results'])->toHaveCount(2);
    expect($result['errors'])->toHaveCount(3);
    expect($result['numErrors'])->toBe(3);
});

it('turns a chunk that fails after an earlier success into a CHUNK_FAILED error row and keeps earlier results', function () {
    [$client] = mockClient([
        jsonResponse(200, ['results' => [['id' => '1']]]),
        jsonResponse(400, ['message' => 'nope']),
    ], maxRetries: 0);
    $inputs = array_map(fn ($i) => ['properties' => ['n' => $i]], range(0, 149));

    $result = $client->crm()->contacts()->batchCreate($inputs);

    expect($result['results'])->toBe([['id' => '1']]);
    expect($result['numErrors'])->toBe(1);
    expect($result['errors'][0]['category'])->toBe('CHUNK_FAILED');
    expect($result['errors'][0]['context']['httpStatus'])->toBe(400);
    expect($result['errors'][0]['context']['inputs'])->toBe(array_slice($inputs, 100));
});

it('throws the ApiException subclass when the first chunk fails', function () {
    [$client] = mockClient([jsonResponse(400, ['message' => 'nope'])], maxRetries: 0);

    $client->crm()->contacts()->batchCreate(array_fill(0, 150, ['properties' => []]));
})->throws(ValidationException::class);

it('returns a merged multi-chunk response as a stdClass in Object format', function () {
    [$client] = mockClient([
        jsonResponse(200, ['results' => [['id' => '1']]]),
        jsonResponse(200, ['results' => [['id' => '2']]]),
    ], maxRetries: 0, format: ResponseFormat::Object);

    $result = $client->crm()->contacts()->batchCreate(array_fill(0, 150, ['properties' => []]));

    expect($result)->toBeInstanceOf(stdClass::class);
    expect($result->results)->toHaveCount(2);
});

it('upsert() POSTs batch/upsert with id, idProperty and properties per row', function () {
    [$client, $mock] = mockClient([jsonResponse(200, ['results' => []])]);
    $row = ['email' => 'a@x.com', 'firstname' => 'A'];

    $client->crm()->contacts()->upsert([$row], by: 'email');

    $request = $mock->getLastRequest();
    expect($request->getMethod())->toBe('POST');
    expect($request->getUri()->getPath())->toBe('/crm/objects/2026-09/contacts/batch/upsert');
    expect(json_decode((string) $request->getBody(), true))->toBe([
        'inputs' => [['id' => 'a@x.com', 'idProperty' => 'email', 'properties' => $row]],
    ]);
});

it('upsert() throws InvalidArgumentException when a row has no value for the by property', function () {
    [$client] = mockClient([]);

    $client->crm()->contacts()->upsert([['firstname' => 'A']], by: 'email');
})->throws(InvalidArgumentException::class);
