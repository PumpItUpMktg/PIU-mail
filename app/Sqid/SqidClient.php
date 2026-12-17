<?php

namespace App\Sqid;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * SQID's identity lookup: GET {api_url}/visitors/{visitorId}/identity with the
 * site's SDK key (SQID docs: read only, "never runs a new identification").
 * Whether a lookup uses credits is not stated, so it runs at most once per
 * visitor, and only when the delivery itself has no home address. Errors
 * carry only the HTTP status, never the key.
 */
final class SqidClient
{
    public function __construct(private readonly string $sdkKey, private readonly string $apiUrl) {}

    public static function fromConfig(): ?self
    {
        $key = (string) config('piu.sqid.sdk_key');

        return $key === '' ? null : new self($key, rtrim((string) config('piu.sqid.api_url'), '/'));
    }

    /**
     * The visitor's record, or null when SQID has none (404).
     *
     * @return array<string, mixed>|null
     */
    public function identity(string $visitorId): ?array
    {
        if (! VisitorRecord::isVisitorId($visitorId)) {
            throw new RuntimeException('Not a SQID visitor id.');
        }
        try {
            $res = Http::timeout(20)->acceptJson()->withUserAgent('PIU-mail')->withToken($this->sdkKey)
                ->get("{$this->apiUrl}/visitors/{$visitorId}/identity");
        } catch (Throwable) {
            throw new RuntimeException('SQID could not be reached.');
        }
        if ($res->status() === 404) {
            return null;
        }
        if (! $res->successful()) {
            throw new RuntimeException("SQID answered HTTP {$res->status()}.");
        }
        $body = $res->json();
        if (! is_array($body)) {
            throw new RuntimeException('SQID answered with something other than JSON.');
        }

        return is_array($body['data'] ?? null) ? $body['data'] : $body;
    }
}
