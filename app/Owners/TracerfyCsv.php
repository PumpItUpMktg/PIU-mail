<?php

namespace App\Owners;

use App\Enums\SuppressionReason;
use App\Jobs\CheckJobyNames;
use App\Jobs\SendPostcard;
use App\Mailing\Eligibility;
use App\Models\HomeOwner;
use App\Models\Parcel;
use App\Models\Suppression;
use App\Models\TargetArea;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The Tracerfy round trip for one Target Area (owner decision 2026-12-12):
 *
 *  - rows(): the homes to trace (included homes that can be mailed, plus the
 *    seed home, i.e. the Joby client's own house, so its owner can be checked
 *    against the Joby client's name), as Tracerfy's address-only upload wants
 *    them: piu_parcel_id, address, city, state, zip.
 *  - import(): Tracerfy's results file, matched back by piu_parcel_id. Only
 *    homes of this area are accepted. Keeps name, mailing address, phones and
 *    emails per home (one row per company + home; a new trace replaces it).
 */
final class TracerfyCsv
{
    public const HEADER = ['piu_parcel_id', 'address', 'city', 'state', 'zip'];

    public const MAX_ROWS = 5000;

    public function __construct(private readonly Eligibility $eligibility) {}

    /** @return list<array{piu_parcel_id: string, address: string, city: string, state: string, zip: string}> */
    public function rows(TargetArea $area): array
    {
        $status = $this->eligibility->forArea($area);
        $ids = $area->members()->where('included', true)->pluck('parcel_id')
            ->reject(fn (string $id) => in_array($status[$id]['status'] ?? Eligibility::ELIGIBLE, [Eligibility::SUPPRESSED, Eligibility::COUNTY_OFF], true))
            ->values()->all();
        if ($area->seed_parcel_id !== null && ! in_array($area->seed_parcel_id, $ids, true)
            && self::danielsLawParcels($area->tenant_id, [$area->seed_parcel_id]) === []) {
            $ids[] = $area->seed_parcel_id;
        }

        return Parcel::query()->whereIn('id', $ids)->orderBy('site_address')->get(['id', 'site_address', 'municipality', 'state', 'site_zip'])
            ->map(fn (Parcel $p) => [
                'piu_parcel_id' => $p->id,
                'address' => (string) $p->site_address,
                'city' => SendPostcard::townName((string) $p->municipality),
                'state' => $p->state ?: 'NJ',
                'zip' => (string) $p->site_zip,
            ])->values()->all();
    }

    /** A town that is a county code, not a name (Chester PA stores "MUNI 61"). Tracerfy needs a real town. */
    public static function cityIsCode(string $city): bool
    {
        return (bool) preg_match('/^(MUNI\b|\d)/i', trim($city)) || trim($city) === '';
    }

    /**
     * @return array{saved: int, no_name: int, not_in_area: int, blocked: int, rows: int}
     */
    public function import(TargetArea $area, string $csv, bool $save = true): array
    {
        $lines = self::parse($csv);
        if ($lines === []) {
            throw new InvalidArgumentException('That file is empty.');
        }
        $header = array_map(fn ($h) => self::column((string) $h), array_shift($lines));
        if (! in_array('piu_parcel_id', $header, true)) {
            throw new InvalidArgumentException('That file has no piu_parcel_id column. Upload the results of the file downloaded from this Target Area.');
        }
        if (count($lines) > self::MAX_ROWS) {
            throw new InvalidArgumentException('That file has more than '.self::MAX_ROWS.' rows.');
        }

        $allowed = $area->members()->pluck('parcel_id')->push($area->seed_parcel_id)->filter()->flip();
        $blocked = self::danielsLawParcels($area->tenant_id, $allowed->keys()->all());
        $stats = ['saved' => 0, 'no_name' => 0, 'not_in_area' => 0, 'blocked' => 0, 'rows' => 0];
        $saved = [];

        DB::transaction(function () use ($lines, $header, $allowed, $blocked, $area, $save, &$stats, &$saved) {
            foreach ($lines as $line) {
                if (array_filter($line, fn ($v) => trim((string) $v) !== '') === []) {
                    continue;
                }
                $stats['rows']++;
                $row = array_combine($header, array_pad(array_slice($line, 0, count($header)), count($header), null));
                $id = trim((string) ($row['piu_parcel_id'] ?? ''));
                if ($id === '' || ! isset($allowed[$id])) {
                    $stats['not_in_area']++;

                    continue;
                }
                if (isset($blocked[$id])) {
                    $stats['blocked']++; // Daniel's Law notice: never keep a name for this home

                    continue;
                }
                $first = self::clean($row['first_name'] ?? null, 80);
                $last = self::clean($row['last_name'] ?? null, 80);
                if ($first === null && $last === null) {
                    $stats['no_name']++; // a miss: keep whatever we had

                    continue;
                }
                if (! $save) {
                    $stats['saved']++; // practice run: counted, never kept

                    continue;
                }
                $values = [
                    'target_area_id' => $area->id,
                    'first_name' => $first,
                    'last_name' => $last,
                    'mail_address' => self::clean($row['mail_address'] ?? null, 255),
                    'mail_city' => self::clean($row['mail_city'] ?? null, 80),
                    'mail_state' => self::clean($row['mail_state'] ?? null, 8),
                    'mail_zip' => self::clean($row['mailing_zip'] ?? $row['mail_zip'] ?? null, 10),
                    'primary_phone' => self::phone($row['primary_phone'] ?? null),
                    'primary_phone_type' => self::clean($row['primary_phone_type'] ?? null, 20),
                    'phones' => self::phones($row),
                    'emails' => self::emails($row),
                    'source' => 'tracerfy',
                    'traced_at' => now(),
                    'joby_push_error' => null,
                    // New or re-traced: waits for a person's review before it is used.
                    'review_status' => HomeOwner::PENDING,
                    'reviewed_at' => null,
                    'reviewed_by' => null,
                ];
                $had = HomeOwner::query()->where('parcel_id', $id)->first();
                if ($had?->edited_at !== null) {
                    // A person corrected this home: keep the name and their choices, and add
                    // only numbers and emails we didn't have (not chosen for Joby).
                    $values['first_name'] = $had->first_name;
                    $values['last_name'] = $had->last_name;
                    $known = array_column((array) $had->phones, 'number');
                    $values['phones'] = array_merge((array) $had->phones, array_values(array_filter($values['phones'], fn ($p) => ! in_array($p['number'], $known, true))));
                    $values['emails'] = array_values(array_unique(array_merge((array) $had->emails, $values['emails'])));
                    $values['primary_phone'] = $had->primary_phone ?? $values['primary_phone'];
                    $values['primary_phone_type'] = $had->primary_phone_type ?? $values['primary_phone_type'];
                }
                HomeOwner::query()->updateOrCreate(['tenant_id' => $area->tenant_id, 'parcel_id' => $id], $values);
                $stats['saved']++;
                $saved[] = $id;
            }
        });

        if ($saved !== []) {
            CheckJobyNames::dispatch($area->tenant_id, $saved);
        }

        return $stats;
    }

    /**
     * Tracerfy's API results file may drop columns it doesn't know. When it has
     * no piu_parcel_id, put it back by matching each row to a home that was sent
     * (street + ZIP, else street + state). Rows that match nothing stay blank
     * and count as "not in this area" on import.
     *
     * @param  list<array{piu_parcel_id: string, address: string, city: string, state: string, zip: string}>  $sent
     */
    public static function withParcelIds(string $csv, array $sent): string
    {
        $lines = self::parse($csv);
        if ($lines === []) {
            return $csv;
        }
        $header = array_map(fn ($h) => self::column((string) $h), $lines[0]);
        if (in_array('piu_parcel_id', $header, true)) {
            return $csv;
        }
        $street = fn ($v) => trim((string) preg_replace('/\s+/', ' ', strtoupper((string) $v)));
        $zip5 = fn ($v) => substr((string) preg_replace('/\D/', '', (string) $v), 0, 5);
        $byZip = $byState = [];
        foreach ($sent as $r) {
            $byZip[$street($r['address']).'|'.$zip5($r['zip'])] = $r['piu_parcel_id'];
            $byState[$street($r['address']).'|'.strtoupper(trim($r['state']))] = $r['piu_parcel_id'];
        }
        $col = array_flip($header);
        $f = fopen('php://temp', 'r+');
        fputcsv($f, array_merge(['piu_parcel_id'], $lines[0]), ',', '"', '');
        foreach (array_slice($lines, 1) as $line) {
            $get = fn (string $c) => isset($col[$c]) ? ($line[$col[$c]] ?? '') : '';
            $addr = $street($get('address'));
            $zip = $zip5($get('zip') ?: $get('site_zip'));
            $id = ($zip !== '' ? ($byZip[$addr.'|'.$zip] ?? null) : null) ?? $byState[$addr.'|'.strtoupper(trim($get('state')))] ?? '';
            fputcsv($f, array_merge([$id], $line), ',', '"', '');
        }
        rewind($f);
        $out = (string) stream_get_contents($f);
        fclose($f);

        return $out;
    }

    /**
     * The rows as a CSV file, for Tracerfy. Each value is written under its own
     * header by key, never by position: rows read back from a jsonb column come
     * with their keys re-sorted (zip, city, state, address, piu_parcel_id).
     */
    public static function toCsv(array $rows): string
    {
        $f = fopen('php://temp', 'r+');
        fputcsv($f, self::HEADER, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($f, array_map(fn (string $column) => (string) ($row[$column] ?? ''), self::HEADER), ',', '"', '');
        }
        rewind($f);
        $out = (string) stream_get_contents($f);
        fclose($f);

        return $out;
    }

    /**
     * Homes with a Daniel's Law notice on file (any brand, never expires).
     *
     * @param  list<string>  $parcelIds
     * @return array<string, int>
     */
    public static function danielsLawParcels(string $tenantId, array $parcelIds): array
    {
        return Suppression::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('reason', SuppressionReason::DanielsLaw)
            ->whereIn('parcel_id', $parcelIds)->pluck('parcel_id')->flip()->all();
    }

    /** @return list<list<string|null>> */
    private static function parse(string $csv): array
    {
        $csv = (string) preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $f = fopen('php://temp', 'r+');
        fwrite($f, $csv);
        rewind($f);
        $out = [];
        while (($line = fgetcsv($f, null, ',', '"', '')) !== false) {
            $out[] = $line;
        }
        fclose($f);

        return $out;
    }

    /** "Email-1" -> "email_1", "Primary Phone" -> "primary_phone". */
    private static function column(string $h): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($h))), '_');
    }

    private static function clean(mixed $v, int $max): ?string
    {
        $v = trim((string) preg_replace('/\s+/', ' ', (string) $v));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    public static function phone(mixed $v): ?string
    {
        $d = (string) preg_replace('/\D/', '', (string) $v);
        if (strlen($d) === 11 && $d[0] === '1') {
            $d = substr($d, 1);
        }

        return strlen($d) === 10 ? $d : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array{number: string, type: string}>
     */
    private static function phones(array $row): array
    {
        $out = [];
        $add = function (mixed $v, string $type) use (&$out) {
            $n = self::phone($v);
            if ($n !== null && ! isset($out[$n])) {
                $out[$n] = ['number' => $n, 'type' => $type];
            }
        };
        $add($row['primary_phone'] ?? null, strtolower((string) ($row['primary_phone_type'] ?? '')) ?: 'primary');
        foreach (range(1, 5) as $i) {
            $add($row["mobile_{$i}"] ?? null, 'mobile');
        }
        foreach (range(1, 3) as $i) {
            $add($row["landline_{$i}"] ?? null, 'landline');
        }

        return array_values($out);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private static function emails(array $row): array
    {
        $out = [];
        foreach (range(1, 5) as $i) {
            $e = strtolower(trim((string) ($row["email_{$i}"] ?? '')));
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && ! in_array($e, $out, true)) {
                $out[] = $e;
            }
        }

        return $out;
    }
}
