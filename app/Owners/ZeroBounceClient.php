<?php

namespace App\Owners;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * ZeroBounce's API v2 (https://www.zerobounce.net/docs), owner decision 2026-12-12.
 *
 * validate() SPENDS CREDITS (1 per email, "unknown" free, recent-use data
 * extra): it runs only from a confirmed "Check emails" press, through
 * CheckOwnerEmails, and is never retried. balance() only reads.
 * ZeroBounce takes the key as a parameter, so errors never carry the URL,
 * the request or the key: only the HTTP status and ZeroBounce's message.
 */
final class ZeroBounceClient
{
    /** Results that mean "don't use this address". */
    public const BAD = ['invalid', 'spamtrap', 'do_not_mail'];

    public function __construct(private readonly string $key) {}

    /** Credits left; throws when ZeroBounce says the key is not valid. */
    public function balance(): ?int
    {
        $res = $this->send(fn () => Http::timeout(30)->acceptJson()->withUserAgent('PIU-mail')
            ->get($this->url('v2/getcredits'), ['api_key' => $this->key]));
        $credits = $res->json('Credits');
        if ((string) $credits === '-1') {
            throw new RuntimeException('ZeroBounce did not accept the API key.');
        }

        return is_numeric($credits) ? (int) $credits : null;
    }

    /**
     * Validate up to batch_size emails (SPENDS CREDITS), with recent-use data.
     *
     * @param  list<string>  $emails
     * @return array<string, array{status: string, sub_status: ?string, active_in_days: ?string}>
     */
    public function validate(array $emails): array
    {
        $res = $this->send(fn () => Http::timeout(150)->acceptJson()->withUserAgent('PIU-mail')
            ->post($this->url('v2/validatebatch'), [
                'api_key' => $this->key,
                'email_batch' => array_map(fn ($e) => ['email_address' => $e, 'ip_address' => null], $emails),
                'activity_data' => (bool) config('piu.zerobounce.activity_data'),
                'timeout' => '60',
            ]));
        $errors = (array) $res->json('errors');
        $out = [];
        foreach ((array) $res->json('email_batch') as $r) {
            $address = strtolower(trim((string) ($r['address'] ?? '')));
            if ($address === '' || ! isset($r['status'])) {
                continue;
            }
            $days = $r['active_in_days'] ?? null;
            $out[$address] = [
                'status' => strtolower((string) $r['status']),
                'sub_status' => filled($r['sub_status'] ?? null) ? strtolower((string) $r['sub_status']) : null,
                'active_in_days' => filled($days) ? (string) $days : null,
            ];
        }
        if ($out === [] && $errors !== []) {
            $first = $errors[0]['error'] ?? $errors[0] ?? 'unknown error';
            throw new RuntimeException('ZeroBounce error: '.$this->clean(is_string($first) ? $first : json_encode($first)));
        }

        return $out;
    }

    /** @param  callable(): Response  $call */
    private function send(callable $call): Response
    {
        try {
            $res = $call();
        } catch (Throwable $e) {
            // The exception text can hold the request URL, which holds the key.
            throw new RuntimeException('Could not reach ZeroBounce ('.class_basename($e).').');
        }
        if ($res->successful() && $res->json('error') === null) {
            return $res;
        }
        $msg = $res->json('error') ?? $res->json('message') ?? '';
        $msg = is_string($msg) ? $this->clean($msg) : '';
        $hint = match (true) {
            $res->status() === 429 => 'ZeroBounce is limiting requests; try again in a few minutes.',
            str_contains(strtolower($msg), 'credit') => 'Not enough ZeroBounce credits.',
            str_contains(strtolower($msg), 'key') => 'ZeroBounce did not accept the API key.',
            default => 'ZeroBounce error.',
        };

        throw new RuntimeException(trim("{$hint} (HTTP {$res->status()}) {$msg}"));
    }

    private function url(string $path): string
    {
        return rtrim((string) config('piu.zerobounce.base_url'), '/').'/'.$path;
    }

    private function clean(string $s): string
    {
        return mb_substr(str_replace($this->key, '[redacted]', (string) preg_replace('/\S{24,}/', '[redacted]', $s)), 0, 200);
    }
}
