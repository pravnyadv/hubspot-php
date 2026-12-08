---
name: hubspot-php
description: Use before writing or reviewing PHP code that calls HubSpot in a project whose composer.json requires pravnyadv/hubspot-php (namespace HubSpot\, HubSpot::withAccessToken, HubSpot::withOAuth, $client->crm()->contacts()). It is not HubSpot's official hubspot/api-client, whose API you may remember; this skill says where the real API and its rules are.
license: MIT
---

# pravnyadv/hubspot-php

This project uses `pravnyadv/hubspot-php`, a framework-free client for HubSpot's date-versioned APIs. It is **not** HubSpot's official `hubspot/api-client`, although both use the `HubSpot\` namespace. Do not write `HubSpot\Factory`, `getCrm()->getContacts()->getBasicApi()`, `SimplePublicObjectInput` or any other call you remember from the official SDK: none of it exists here.

Before writing HubSpot code:

1. Read `vendor/pravnyadv/hubspot-php/README.md`, all of it. Its **Gotchas** section holds the HubSpot rules the code cannot show: batches split at 100 inputs, `207` partial failures and `CHUNK_FAILED` rows, the 10,000 search cap and the `hs_object_id` walk past it, which errors to retry, and OAuth across several workers.
2. Find the method in the source, not from memory. Product groups are in `vendor/pravnyadv/hubspot-php/src/Api/*Api.php` (`$client->crm()`, `cms()`, `marketing()`, ...); each returns a resource class in `src/Resources/` whose public methods and docblocks are the API. Exceptions are in `src/Exceptions/`, OAuth in `src/Auth/`.
3. For an endpoint with no method, use `$client->request($method, $path)` with a path from `vendor/pravnyadv/hubspot-php/docs/verified-paths.md`. Never write a `/v1/`, `/v3/` or `/v4/` path.

Rules that hold everywhere:

- Responses are HubSpot's decoded JSON, as `stdClass` by default (`$contact->properties->email`) or arrays with `ResponseFormat::Assoc`. There are no model classes.
- Retries, backoff and timeouts are built in. Do not add your own retry or `sleep()` loop.
- Never `catch (ApiException) { return null; }`. Catch the specific exception you handle, or use `find()` when a missing record is normal.
- In tests, pass `new Client($auth, $guzzleClientOnAMockHandler)` and never call HubSpot.
