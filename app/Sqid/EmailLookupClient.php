<?php

namespace App\Sqid;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Tracerfy's instant reverse email append (owner decision 2026-12-17: "build
 * it using tracerfy"). Tracerfy runs it on FastAppend's server, "a Tracerfy
 * company". SPENDS CREDITS on a hit (Tracerfy's page: 20 cents a hit, misses
 * free), so it runs only from a "Find home" press and is never retried.
 *
 * The key is the company's Tracerfy key unless TRACERFY_EMAIL_LOOKUP_KEY is
 * set (Tracerfy's page doesn't say whether the Tracerfy key works there).
 * Errors carry the HTTP status and Tracerfy's message only, never the key.
 */
final class EmailLookupClient
{
    public function __construct(private readonly string $key) {}

    /**
     * One lookup (SPENDS CREDITS on a hit).
     *
     * @return array<string, mixed> Tracerfy's answer: hit, credits_deducted, matched_people[]
     */
    public function lookup(string $email): array
    {
        try {
            $res = Http::timeout(30)->acceptJson()->asJson()->withToken($this->key)->withUserAgent('PIU-mail')
                ->post((string) config('piu.tracerfy.email_lookup_url'), ['email' => $email]);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Tracerfy ('.class_basename($e).').');
        }

        return (array) $this->checked($res)->json();
    }

    private function checked(Response $res): Response
    {
        if ($res->successful() && is_array($res->json())) {
            return $res;
        }
        if ($res->successful()) {
            throw new RuntimeException('Tracerfy answered with something that is not JSON (HTTP '.$res->status().').');
        }
        $msg = $res->json('detail') ?? $res->json('message') ?? $res->json('error.message') ?? $res->json('error');
        $msg = is_string($msg) ? mb_substr((string) preg_replace('/\S{24,}/', '[redacted]', $msg), 0, 160) : '';
        $hint = match ($res->status()) {
            401, 403 => 'Tracerfy did not accept the key for email lookups.',
            402 => 'Not enough Tracerfy credits.',
            429 => 'Tracerfy is limiting requests; try again in a few minutes.',
            default => 'Tracerfy error.',
        };

        throw new RuntimeException(trim("{$hint} (HTTP {$res->status()}) {$msg}"));
    }
}
