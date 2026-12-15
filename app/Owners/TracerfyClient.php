<?php

namespace App\Owners;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Tracerfy's API (https://tracerfy.com, Bearer key), owner decision 2026-12-12.
 *
 * trace() and dncScrub() SPEND CREDITS: they run only from a "Trace owners" or
 * "Check phones" press (or an automatic Target Area), through SubmitTracerfyTrace
 * or CheckOwnerPhones, and are never retried (a retry could charge twice).
 * Everything else only reads. Errors carry the HTTP status and Tracerfy's
 * message only, never the key.
 */
final class TracerfyClient
{
    public function __construct(private readonly string $key) {}

    /** True when pointed at Tracerfy's practice server (fake data, no credits). */
    public static function practice(): bool
    {
        return str_contains((string) parse_url((string) config('piu.tracerfy.base_url'), PHP_URL_HOST), 'mock.');
    }

    /** Credits left on the account, or null when Tracerfy doesn't say. */
    public function balance(): ?float
    {
        $b = $this->checked($this->http()->get($this->url('v1/api/analytics/')))->json('balance');
        if (is_array($b)) {
            $b = $b['credits'] ?? $b['balance'] ?? null;
        }

        return is_numeric($b) ? (float) $b : null;
    }

    /**
     * Start a batch trace (SPENDS CREDITS). $csv has the columns piu_parcel_id,
     * address, city, state, zip. Returns Tracerfy's queue id.
     */
    public function trace(string $csv, string $traceType, string $fileName = 'piu-mail-trace.csv'): string
    {
        try {
            $res = $this->http()->timeout(120)
                ->attach('csv_file', $csv, $fileName, ['Content-Type' => 'text/csv'])
                ->post($this->url('v1/api/trace/'), [
                    'address_column' => 'address',
                    'city_column' => 'city',
                    'state_column' => 'state',
                    'zip_column' => 'zip',
                    'trace_type' => $traceType,
                ]);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Tracerfy ('.class_basename($e).').');
        }
        $id = $this->checked($res)->json('queue_id') ?? $res->json('id');
        if ($id === null || $id === '') {
            throw new RuntimeException('Tracerfy did not return a queue id.');
        }

        return (string) $id;
    }

    /**
     * One queue's state from Tracerfy's queue list (newest first), or null if
     * it isn't on the first pages yet.
     *
     * @return array{pending: bool, download_url: ?string, credits_deducted: ?int, rows_uploaded: ?int}|null
     */
    public function queue(string $queueId, int $pages = 3): ?array
    {
        for ($page = 1; $page <= $pages; $page++) {
            $res = $this->checked($this->http()->get($this->url('v1/api/queues/'), ['page' => $page]));
            $list = array_is_list((array) $res->json()) ? (array) $res->json() : (array) ($res->json('results') ?? $res->json('data') ?? $res->json('queues') ?? []);
            foreach ($list as $q) {
                if ((string) ($q['id'] ?? $q['queue_id'] ?? '') === $queueId) {
                    return [
                        'pending' => (bool) ($q['pending'] ?? true),
                        'download_url' => filled($q['download_url'] ?? null) ? (string) $q['download_url'] : null,
                        'credits_deducted' => isset($q['credits_deducted']) ? (int) $q['credits_deducted'] : null,
                        'rows_uploaded' => isset($q['rows_uploaded']) ? (int) $q['rows_uploaded'] : null,
                    ];
                }
            }
            if (count($list) < 100) {
                break;
            }
        }

        return null;
    }

    /**
     * Start a DNC scrub of 10-digit phones (SPENDS CREDITS, 1 per phone):
     * federal and state Do Not Call lists and known litigators. Returns
     * Tracerfy's DNC queue id. Runs only from a "Check phones" press, through
     * CheckOwnerPhones, and is never retried.
     *
     * @param  list<string>  $phones
     */
    public function dncScrub(array $phones): string
    {
        try {
            $res = $this->http()->timeout(120)->post($this->url('v2/api/dnc/scrub/'), ['phones' => array_values($phones)]);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Tracerfy ('.class_basename($e).').');
        }
        $id = $this->checked($res)->json('dnc_queue_id') ?? $res->json('queue_id') ?? $res->json('id');
        if ($id === null || $id === '') {
            throw new RuntimeException('Tracerfy did not return a DNC queue id.');
        }

        return (string) $id;
    }

    /**
     * One DNC scrub's state. Reads only.
     *
     * @return array{pending: bool, download_url: ?string, phones_checked: ?int, phones_clean: ?int, credits_deducted: ?int}
     */
    public function dncQueue(string $queueId): array
    {
        $q = (array) $this->checked($this->http()->get($this->url('v2/api/dnc/queue/'.rawurlencode($queueId))))->json();

        return [
            'pending' => (bool) ($q['pending'] ?? true),
            'download_url' => filled($q['download_url'] ?? null) ? (string) $q['download_url'] : null,
            'phones_checked' => isset($q['phones_checked']) ? (int) $q['phones_checked'] : null,
            'phones_clean' => isset($q['phones_clean']) ? (int) $q['phones_clean'] : null,
            'credits_deducted' => isset($q['credits_deducted']) ? (int) $q['credits_deducted'] : null,
        ];
    }

    /** The results CSV (every row sent, misses with empty columns). The link is Tracerfy's own; the key is not sent to it. */
    public function download(string $url): string
    {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Tracerfy gave a results link that is not https.');
        }
        try {
            $res = Http::timeout(120)->retry(2, 2000, throw: false)->get($url);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not download Tracerfy\'s results ('.class_basename($e).').');
        }
        if (! $res->successful()) {
            throw new RuntimeException('Could not download Tracerfy\'s results (HTTP '.$res->status().').');
        }

        return $res->body();
    }

    private function http(): PendingRequest
    {
        return Http::timeout(30)->acceptJson()->withToken($this->key)->withUserAgent('PIU-mail');
    }

    private function url(string $path): string
    {
        return rtrim((string) config('piu.tracerfy.base_url'), '/').'/'.$path;
    }

    private function checked(Response $res): Response
    {
        if ($res->successful()) {
            return $res;
        }
        $msg = $res->json('detail') ?? $res->json('message') ?? $res->json('error.message') ?? $res->json('error');
        $msg = is_string($msg) ? mb_substr((string) preg_replace('/\S{24,}/', '[redacted]', $msg), 0, 200) : '';
        $hint = match ($res->status()) {
            401 => 'Tracerfy did not accept the API key.',
            402 => 'Not enough Tracerfy credits.',
            403 => 'Tracerfy refused the request (account suspended or not yours).',
            429 => 'Tracerfy is limiting requests; try again in a few minutes.',
            default => 'Tracerfy error.',
        };

        throw new RuntimeException(trim("{$hint} (HTTP {$res->status()}) {$msg}"));
    }
}
