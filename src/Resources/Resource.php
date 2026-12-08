<?php

declare(strict_types=1);

namespace HubSpot\Resources;

use Closure;
use HubSpot\Client;
use HubSpot\Exceptions\ApiException;
use HubSpot\Exceptions\NotFoundException;
use HubSpot\ResponseFormat;

/**
 * Base for every resource. Holds the Client and resolves the date-based version
 * a resource stamps into its own paths ("/crm/owners/{$this->version()}").
 *
 * Version resolution, most specific wins: a per-resource override passed to the
 * factory (e.g. $client->lists('2026-03')) beats the client-wide default. This
 * lets a caller pin one API family to an older dated version when HubSpot has
 * not shipped the new one for that path yet, while everything else stays
 * current. A family that versions independently (Forms) passes its own default
 * as the override.
 */
abstract class Resource
{
    public function __construct(
        protected readonly Client $client,
        private readonly ?string $version = null,
    ) {}

    protected function version(): string
    {
        return $this->version ?? $this->client->version();
    }

    /**
     * Drop null values so optional query/body params are omitted rather than
     * sent as empty. Keeps 0 and '' and false, which are meaningful values.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function filterNull(array $params): array
    {
        return array_filter($params, static fn ($value): bool => $value !== null);
    }

    /**
     * Run a read, returning null when HubSpot answers 404. Every other failure
     * still throws, so an outage or rate limit never reads as "not there".
     *
     * @param  Closure(): (array<mixed>|object)  $read
     * @return array<mixed>|object|null
     */
    protected function orNull(Closure $read): array|object|null
    {
        try {
            return $read();
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * POST a HubSpot batch operation body of {"inputs": [...]}, split into
     * calls of at most $chunkSize inputs. More than one chunk merges every
     * call's `results` and `errors` into one response. A chunk that throws after
     * an earlier one was written becomes an error row (category CHUNK_FAILED,
     * its inputs under context.inputs) so the written ids are not lost; a
     * failing first chunk still throws.
     *
     * @param  list<mixed>  $inputs
     * @return array<mixed>|object
     */
    protected function batch(string $path, array $inputs, int $chunkSize = 100): array|object
    {
        $chunks = array_chunk($inputs, $chunkSize);
        if (count($chunks) <= 1) {
            return $this->client->request('POST', $path, ['json' => ['inputs' => $inputs]]);
        }

        $merged = ['results' => [], 'errors' => []];
        foreach ($chunks as $i => $chunk) {
            try {
                $response = (array) $this->client->request('POST', $path, ['json' => ['inputs' => $chunk]]);
            } catch (ApiException $e) {
                if ($i === 0) {
                    throw $e;
                }
                $response = ['errors' => [$this->chunkError($e, $chunk)]];
            }
            $merged = [
                ...$merged,
                ...$response,
                'results' => [...$merged['results'], ...$response['results'] ?? []],
                'errors' => [...$merged['errors'], ...$response['errors'] ?? []],
            ];
        }

        if ($merged['errors'] === []) {
            unset($merged['errors'], $merged['numErrors']);
        } else {
            $merged['numErrors'] = count($merged['errors']);
        }

        return $this->inFormat($merged);
    }

    /**
     * @param  list<mixed>  $inputs
     * @return array<string, mixed>|object
     */
    private function chunkError(ApiException $e, array $inputs): array|object
    {
        return $this->inFormat([
            'status' => 'error',
            'category' => 'CHUNK_FAILED',
            'message' => $e->getMessage(),
            'context' => ['httpStatus' => $e->status, 'inputs' => $inputs],
        ]);
    }

    /**
     * Shape a top-level map built here like a decoded response; nested values
     * already came decoded in the client's format.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|object
     */
    private function inFormat(array $data): array|object
    {
        return $this->client->responseFormat() === ResponseFormat::Object ? (object) $data : $data;
    }
}
