<?php

namespace App\Joby;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Read-only Joby Developer API client (https://api.joby.io/v1, Bearer key).
 *
 * PRIVACY: Joby leads carry first/last name, phone and email. Only the fields
 * in LEAD_FIELDS are kept on joby_jobs; the client's name rides along as
 * `_client_name` for the owner-name check (owner decision 2026-12-12), which
 * compares it in memory and keeps only the result. Phones, emails, notes and
 * custom fields are dropped. Errors carry the HTTP status and Joby's message
 * only, never the key or a response body with customer data.
 *
 * Writes (owner decision 2026-12-12): createLead() adds a mailed neighbor as a
 * Joby lead. It needs a key that can create leads; it is never retried on a
 * server error (a retry could create the lead twice), only on 429.
 */
final class JobyClient
{
    /** The only lead fields PIU-mail keeps. */
    public const LEAD_FIELDS = ['id', 'lead_number', 'status', 'job_type', 'ad_source', 'job_source', 'address', 'unit',
        'city', 'state', 'postal_code', 'lead_datetime', 'created_at', 'updated_at', 'status_changed_at'];

    public const PAGE_SIZE = 1000;

    public function __construct(private readonly string $key) {}

    /**
     * Leads updated on or after $since, every page (newest first).
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function leadsUpdatedSince(CarbonImmutable $since): Generator
    {
        $cursor = null;
        do {
            $res = $this->get('leads', array_filter([
                'updated_since' => $since->utc()->format('Y-m-d\TH:i:s\Z'),
                'limit' => self::PAGE_SIZE,
                'cursor' => $cursor,
            ]));
            foreach ((array) $res->json('data', []) as $lead) {
                yield self::safeLead((array) $lead) + ['_client_name' => self::clientName((array) $lead)];
            }
            $cursor = $res->json('next_cursor');
        } while (is_string($cursor) && $cursor !== '');
    }

    /**
     * One lead as Joby sends it (names included). Callers keep only what they
     * need in memory; nothing from here is stored as is.
     *
     * @return array<string, mixed>
     */
    public function lead(string $id): array
    {
        return (array) $this->get('leads/'.rawurlencode($id), [])->json('data', []);
    }

    /**
     * Create a lead. Joby links it to an existing client with the same phone or
     * email and answers `existing_open_lead: true` (200) instead of making a
     * second open lead from the same source within 24 hours.
     *
     * @param  array<string, mixed>  $lead
     * @return array{id: ?string, client_id: ?string, existing: bool}
     */
    public function createLead(array $lead): array
    {
        $res = $this->post('leads', $lead);

        return [
            'id' => ($id = $res->json('data.id')) !== null ? (string) $id : null,
            'client_id' => ($cid = $res->json('data.client_id')) !== null ? (string) $cid : null,
            'existing' => (bool) ($res->json('existing_open_lead') ?? $res->json('data.existing_open_lead') ?? false),
        ];
    }

    /**
     * Set custom fields on a Joby client (PATCH /clients/{id}); returns the
     * client's custom fields as Joby sends them back.
     *
     * @param  array<string, string>  $fields
     * @return array<mixed>
     */
    public function updateClientFields(string $clientId, array $fields): array
    {
        return (array) ($this->send('patch', 'clients/'.rawurlencode($clientId), ['custom_fields' => $fields])->json('data.custom_fields') ?? []);
    }

    /**
     * The client's first and last name, for the owner-name check only.
     *
     * @param  array<string, mixed>  $lead
     * @return array{first: ?string, last: ?string}
     */
    public static function clientName(array $lead): array
    {
        $first = trim((string) ($lead['first_name'] ?? ''));
        $last = trim((string) ($lead['last_name'] ?? ''));

        return ['first' => $first === '' ? null : mb_substr($first, 0, 80), 'last' => $last === '' ? null : mb_substr($last, 0, 80)];
    }

    /** @return list<string> lead status names */
    public function leadStatuses(): array
    {
        return collect((array) $this->get('lead_statuses', ['limit' => 200])->json('data', []))->pluck('name')->filter()->values()->all();
    }

    /**
     * Money on a job's invoices: invoiced total and amount paid so far.
     *
     * @return array{invoiced: float, paid: float}
     */
    public function invoiceTotals(string $leadId): array
    {
        $invoiced = 0.0;
        $paid = 0.0;
        foreach ((array) $this->get('invoices', ['lead_id' => $leadId, 'limit' => 100])->json('data', []) as $inv) {
            $total = (float) ($inv['total_price'] ?? 0);
            $invoiced += $total;
            $paid += max(0.0, $total - (float) ($inv['remaining_balance'] ?? $total));
        }

        return ['invoiced' => round($invoiced, 2), 'paid' => round($paid, 2)];
    }

    /**
     * Keeps LEAD_FIELDS, plus the assigned field tech's FIRST name only
     * (owner-approved exception 2026-12-01: our own staff, never a customer).
     *
     * @param  array<string, mixed>  $lead
     */
    public static function safeLead(array $lead): array
    {
        return array_intersect_key($lead, array_flip(self::LEAD_FIELDS))
            + ['tech_first_name' => self::firstName($lead['primary_field_worker_name'] ?? null), 'field_workers' => self::fieldWorkers($lead)];
    }

    /**
     * Every assigned field worker, primary first, as [{id, first}] (Joby's
     * worker id + FIRST name only; nothing else from field_workers is kept).
     *
     * @param  array<string, mixed>  $lead
     * @return list<array{id: string, first: ?string}>
     */
    public static function fieldWorkers(array $lead): array
    {
        $out = [];
        foreach ((array) ($lead['field_workers'] ?? []) as $w) {
            if (is_array($w) && filled($w['id'] ?? null)) {
                $out[(string) $w['id']] = ['id' => mb_substr((string) $w['id'], 0, 64), 'first' => self::firstName($w['name'] ?? null)];
            }
        }
        $primary = $lead['primary_field_worker_id'] ?? null;
        if (filled($primary) && ! isset($out[(string) $primary])) {
            $out = [(string) $primary => ['id' => mb_substr((string) $primary, 0, 64), 'first' => self::firstName($lead['primary_field_worker_name'] ?? null)]] + $out;
        }

        return array_values($out);
    }

    /** "Mike O'Brien" -> "Mike"; never more than the first word. */
    public static function firstName(mixed $fullName): ?string
    {
        $first = preg_split('/\s+/', trim((string) $fullName))[0] ?? '';
        $first = mb_substr((string) preg_replace("/[^\p{L}'\-]/u", '', $first), 0, 40);

        return $first === '' ? null : $first;
    }

    /** @param  array<string, mixed>  $body */
    private function post(string $path, array $body): Response
    {
        return $this->send('post', $path, $body);
    }

    /**
     * A write. Retried only on 429 (rate limit), never on 5xx: a write that
     * timed out may have happened.
     *
     * @param  array<string, mixed>  $body
     */
    private function send(string $method, string $path, array $body): Response
    {
        try {
            $res = Http::timeout(30)->acceptJson()->asJson()->withToken($this->key)
                ->retry(2, 2000, fn (Throwable $e) => $e instanceof RequestException && $e->response->status() === 429, throw: false)
                ->{$method}(rtrim((string) config('piu.joby.base_url'), '/').'/'.$path, $body);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Joby ('.class_basename($e).').');
        }

        return $this->checked($res);
    }

    /** @param  array<string, mixed>  $query */
    private function get(string $path, array $query): Response
    {
        try {
            $res = Http::timeout(30)->acceptJson()->withToken($this->key)
                ->retry(2, 2000, fn (Throwable $e) => ! $e instanceof RequestException || $e->response->status() === 429 || $e->response->serverError(), throw: false)
                ->get(rtrim((string) config('piu.joby.base_url'), '/').'/'.$path, $query);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Joby ('.class_basename($e).').');
        }

        return $this->checked($res);
    }

    private function checked(Response $res): Response
    {
        if (! $res->successful()) {
            $message = (string) ($res->json('error.message') ?? $res->json('message') ?? '');
            throw new RuntimeException(trim('Joby HTTP '.$res->status().': '.str_replace($this->key, '***', mb_substr($message, 0, 200))));
        }

        return $res;
    }
}
