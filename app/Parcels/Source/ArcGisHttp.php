<?php

namespace App\Parcels\Source;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * ArcGIS REST requests shared by the NJ and PA parcel sources: errors never
 * carry the response body (it could hold owner fields), and a body over the
 * size cap is abandoned mid-download so a huge page can't exhaust memory.
 *
 * Users need $timeout and $maxResponseBytes properties.
 */
trait ArcGisHttp
{
    abstract protected function sourceLabel(): string;

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    protected function get(string $url, array $query, string $operation): array
    {
        try {
            $response = $this->http()->get($url, $query);
        } catch (ConnectionException $e) {
            throw new SourceRequestException("{$this->sourceLabel()} {$operation}: connection failed ({$e->getMessage()})");
        }

        return $this->decode($response, $operation);
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(Response $response, string $operation): array
    {
        if (! $response->successful()) {
            // Deliberately no body: it could contain owner fields.
            throw new SourceRequestException("{$this->sourceLabel()} {$operation}: HTTP {$response->status()}");
        }

        $json = json_decode($this->readCapped($response, $operation), true);
        if (! is_array($json)) {
            throw new SourceRequestException("{$this->sourceLabel()} {$operation}: response was not JSON");
        }

        if (isset($json['error'])) {
            $code = $json['error']['code'] ?? '?';
            $message = mb_substr((string) ($json['error']['message'] ?? 'unknown'), 0, 200);
            throw new SourceRequestException("{$this->sourceLabel()} {$operation}: ArcGIS error {$code}: {$message}");
        }

        return $json;
    }

    /**
     * Read the body as a stream and stop as soon as it passes the size cap,
     * before it can exhaust the worker's memory. A huge page (Ocean's coastal
     * parcels reached 132 MB per 2,000 records) then fails fast and the
     * importer fetches it in smaller pieces instead.
     */
    protected function readCapped(Response $response, string $operation): string
    {
        $stream = $response->toPsrResponse()->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $body = '';
        while (! $stream->eof()) {
            $body .= $stream->read(1024 * 1024);
            if (strlen($body) > $this->maxResponseBytes) {
                $stream->close();
                $mb = round($this->maxResponseBytes / 1024 / 1024, 1);

                throw new SourceRequestException("{$this->sourceLabel()} {$operation}: response too large (over {$mb} MB)");
            }
        }

        return $body;
    }

    protected function http(): PendingRequest
    {
        return Http::timeout($this->timeout)
            ->connectTimeout(20)
            ->withOptions(['stream' => true, 'read_timeout' => 60])
            ->acceptJson()
            ->withUserAgent('PIU-mail parcel importer')
            // Retry brief connection blips, but not timeouts: a page that timed
            // out will time out again, and the importer splits it instead.
            ->retry(3, 2000, fn ($e) => ! str_contains($e->getMessage(), 'timed out'), throw: false);
    }
}
