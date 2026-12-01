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
 * in LEAD_FIELDS ever leave this class; everything else is dropped in memory
 * (locked decision: no names are ever stored). Errors carry the HTTP status
 * and Joby's message only, never the key or a response body with customer data.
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
                yield self::safeLead((array) $lead);
            }
            $cursor = $res->json('next_cursor');
        } while (is_string($cursor) && $cursor !== '');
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
        if (! $res->successful()) {
            $message = (string) ($res->json('error.message') ?? $res->json('message') ?? '');
            throw new RuntimeException(trim('Joby HTTP '.$res->status().': '.str_replace($this->key, '***', mb_substr($message, 0, 200))));
        }

        return $res;
    }
}
