<?php

namespace App\Lob;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Thin Lob API client (Basic auth: key as username, blank password).
 *
 * - The key is never logged or put in exceptions (errors carry Lob's message
 *   and status only).
 * - Postcards are created with an Idempotency-Key, so a retried job never
 *   mails a home twice.
 * - Test mode (test_ key): Lob renders the postcard but never prints, mails
 *   or bills it; address checks return simulated answers.
 */
final class LobClient
{
    public const BASE = 'https://api.lob.com/v1/';

    public function configured(): bool
    {
        return $this->key() !== '';
    }

    public function testMode(): bool
    {
        return ! str_starts_with($this->key(), 'live_');
    }

    /**
     * US address check. Returns Lob's deliverability plus the postal fields
     * (city, ZIP+4) the parcel data lacks.
     *
     * @return array{deliverability: string, primary_line: string, secondary_line: string, city: string, state: string, zip: string, zip_plus4: string}
     */
    public function verify(string $primaryLine, string $zip, ?string $city = null, string $state = 'NJ'): array
    {
        $res = $this->send(fn () => $this->http()->asForm()->post(self::BASE.'us_verifications', array_filter([
            'primary_line' => $primaryLine,
            'city' => $city,
            'state' => $state,
            'zip_code' => $zip,
        ])));

        return [
            'deliverability' => (string) $res->json('deliverability'),
            'primary_line' => (string) $res->json('primary_line'),
            'secondary_line' => (string) $res->json('secondary_line'),
            'city' => (string) $res->json('components.city'),
            'state' => (string) $res->json('components.state'),
            'zip' => (string) $res->json('components.zip_code'),
            'zip_plus4' => (string) $res->json('components.zip_code_plus_4'),
            'zip_code_type' => (string) $res->json('components.zip_code_type'),
            'record_type' => (string) $res->json('components.record_type'),
            'carrier_route_type' => (string) $res->json('components.carrier_route_type'),
        ];
    }

    /**
     * @param  array<string, mixed>  $postcard  Lob postcard fields (to, front, back, size, ...)
     * @return array{id: string, expected_delivery_date: string|null, url: string|null}
     */
    public function createPostcard(array $postcard, string $idempotencyKey): array
    {
        $res = $this->send(fn () => $this->http()->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->asJson()->post(self::BASE.'postcards', $postcard));

        return [
            'id' => (string) $res->json('id'),
            'expected_delivery_date' => $res->json('expected_delivery_date'),
            'url' => $res->json('url'),
        ];
    }

    /** Fetch one template to prove it exists (used when a design is saved and by piu:check-lob). */
    public function template(string $id): array
    {
        return $this->send(fn () => $this->http()->get(self::BASE.'templates/'.rawurlencode($id)))->json();
    }

    private function send(callable $call): Response
    {
        try {
            /** @var Response $res */
            $res = $call();
        } catch (Throwable $e) {
            throw new LobException('Could not reach Lob ('.class_basename($e).').', 0, transient: true);
        }

        if (! $res->successful()) {
            $message = (string) ($res->json('error.message') ?? 'HTTP '.$res->status());
            $message = str_replace($this->key(), '***', $message);

            throw new LobException($message, $res->status(), transient: $res->status() === 429 || $res->serverError());
        }

        return $res;
    }

    private function http(): PendingRequest
    {
        return Http::timeout(20)->acceptJson()->withBasicAuth($this->key(), '');
    }

    private function key(): string
    {
        return (string) config('piu.lob.key');
    }
}
