<?php

namespace App\Owners;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Twilio Lookup v2 (owner decision 2026-12-15), HTTP Basic with an API key SID
 * and secret (an Account SID and Auth Token work the same way).
 *
 * Every lookup SPENDS MONEY (line type 0.8 cents, line status 0.7 cents): they
 * run only from CheckOwnerPhones and are never retried. Errors carry the HTTP
 * status and Twilio's message only, never the key or secret.
 */
final class TwilioLookupClient
{
    public function __construct(private readonly string $key, private readonly string $secret) {}

    /**
     * Line type of a 10-digit US number (SPENDS MONEY).
     *
     * @return array{valid: bool, type: ?string, carrier: ?string}
     */
    public function lineType(string $number): array
    {
        $j = $this->lookup($number, 'line_type_intelligence');
        if ($j === null) {
            return ['valid' => false, 'type' => null, 'carrier' => null];
        }
        $lti = (array) ($j['line_type_intelligence'] ?? []);

        return [
            'valid' => (bool) ($j['valid'] ?? true),
            'type' => filled($lti['type'] ?? null) ? (string) $lti['type'] : null,
            'carrier' => filled($lti['carrier_name'] ?? null) ? mb_substr((string) $lti['carrier_name'], 0, 80) : null,
        ];
    }

    /** Line status of a 10-digit US number, lower case (active, reachable, unreachable, inactive, unknown). SPENDS MONEY. */
    public function lineStatus(string $number): string
    {
        $j = $this->lookup($number, 'line_status');
        if ($j === null) {
            return 'inactive';
        }
        $ls = array_change_key_case((array) ($j['line_status'] ?? []));
        $status = strtolower((string) ($ls['status'] ?? ''));

        return in_array($status, ['active', 'reachable', 'unreachable', 'inactive'], true) ? $status : 'unknown';
    }

    /** @return array<string, mixed>|null null when Twilio says the number doesn't exist (404) */
    private function lookup(string $number, string $fields): ?array
    {
        $url = rtrim((string) config('piu.phone_checks.twilio_base_url'), '/').'/v2/PhoneNumbers/'.rawurlencode('+1'.$number);
        try {
            $res = Http::timeout(30)->acceptJson()->withBasicAuth($this->key, $this->secret)->withUserAgent('PIU-mail')
                ->get($url, ['Fields' => $fields]);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Twilio ('.class_basename($e).').');
        }
        if ($res->status() === 404) {
            return null;
        }

        return (array) $this->checked($res)->json();
    }

    private function checked(Response $res): Response
    {
        if ($res->successful()) {
            return $res;
        }
        $msg = $res->json('message') ?? $res->json('detail');
        $msg = is_string($msg) ? mb_substr((string) preg_replace('/\S{24,}/', '[redacted]', $msg), 0, 200) : '';
        $hint = match ($res->status()) {
            401 => 'Twilio did not accept the API key and secret.',
            402 => 'The Twilio account is out of funds.',
            403 => 'Twilio refused the request (Lookup not allowed on this account).',
            429 => 'Twilio is limiting requests; try again in a few minutes.',
            default => 'Twilio error.',
        };

        throw new RuntimeException(trim("{$hint} (HTTP {$res->status()}) {$msg}"));
    }
}
