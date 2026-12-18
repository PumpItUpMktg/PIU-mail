<?php

namespace App\Http\Controllers;

use App\Jobs\CheckJobyNames;
use App\Models\HomeOwner;
use App\Models\Parcel;
use App\Models\TargetArea;
use App\Models\Tenant;
use App\Owners\EmailChecks;
use App\Owners\PhoneChecks;
use App\Owners\TracerfyCsv;
use App\Owners\ZeroBounceClient;
use App\Sqid\VisitorOwner;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Review owner names for one Target Area after a trace or an upload. Only
 * approved names go on postcards and into Joby; the rest mail as "Current
 * Resident" (owner decision 2026-12-12).
 */
class OwnerReviewController extends Controller
{
    public function show(Request $request, TracerfyCsv $csv, EmailChecks $checks, PhoneChecks $phoneChecks, string $id): Response
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('view', $area);

        $rows = $csv->rows($area);
        $ids = array_column($rows, 'piu_parcel_id');
        $parcels = Parcel::query()->whereIn('id', $ids)->get(['id', 'site_address', 'site_zip'])->keyBy('id');
        $owners = HomeOwner::query()->whereIn('parcel_id', $ids)->get()->keyBy('parcel_id');

        $homes = collect($rows)->map(function (array $r) use ($parcels, $owners) {
            $o = $owners[$r['piu_parcel_id']] ?? null;
            $p = $parcels[$r['piu_parcel_id']] ?? null;

            return [
                'parcel_id' => $r['piu_parcel_id'],
                'address' => $r['address'],
                'city' => $r['city'],
                'name' => $o?->displayName(),
                'owner_occupied' => $o !== null && $p !== null ? $o->livesAt($p) : null,
                'mail_address' => $o === null ? null : trim(implode(', ', array_filter([$o->mail_address, $o->mail_city, trim($o->mail_state.' '.$o->mail_zip)]))),
                'phones' => $o === null ? 0 : count($o->keptPhones()),
                'emails' => $o === null ? 0 : count($o->keptEmails()),
                'detail' => $o === null || $o->fullName() === null ? null : [
                    'first_name' => (string) $o->first_name,
                    'last_name' => (string) $o->last_name,
                    'second_first_name' => (string) $o->second_first_name,
                    'second_last_name' => (string) $o->second_last_name,
                    'phones' => array_map(fn ($p) => ['number' => $p['number'], 'type' => (string) ($p['type'] ?? ''),
                        'keep' => ! in_array($p['number'], (array) ($o->dropped['phones'] ?? []), true),
                        'do_not_call' => $o->isDoNotCall($p['number']), 'tags' => self::phoneTags($o->phoneCheck($p['number']), $o->callerNameMatch($p['number']))], (array) $o->phones),
                    'emails' => array_map(fn ($e) => ['email' => $e, 'keep' => ! in_array($e, (array) ($o->dropped['emails'] ?? []), true),
                        'check' => self::checkLabel($o->emailCheck($e))], (array) $o->emails),
                    'joby_phone' => $o->jobyPhone(),
                    'joby_phone_2' => $o->jobyPhone2(),
                    'joby_email' => $o->jobyEmail(),
                    'edited_at' => $o->edited_at?->setTimezone(config('piu.timezone'))->format('M j, g:i A'),
                ],
                'status' => $o === null || $o->fullName() === null ? 'not_found' : $o->review_status,
                'traced_at' => $o?->traced_at?->setTimezone(config('piu.timezone'))->format('M j, Y'),
                'from_visitor' => $o?->source === VisitorOwner::SOURCE,
            ];
        })->values();

        return Inertia::render('TargetAreas/Owners', [
            'area' => ['id' => $area->id, 'name' => $area->name],
            'homes' => $homes,
            'canReview' => $request->user()->can('owners', $area),
            'emailCheck' => $request->user()->can('owners', $area) ? [
                'to_check' => $checks->plan($area)['count'],
                'has_key' => Tenant::query()->find($area->tenant_id)?->zerobounceKey() !== null,
                'recheck_days' => (int) config('piu.zerobounce.recheck_days'),
                'last' => EmailChecks::status($area) ?: null,
            ] : null,
            'phoneCheck' => $request->user()->can('owners', $area) ? (function () use ($area, $phoneChecks) {
                $plan = $phoneChecks->plan($area);
                $tenant = Tenant::query()->find($area->tenant_id);

                return [
                    'to_check' => $plan['count'], 'dnc' => $plan['dnc'], 'line' => $plan['line'], 'status' => $plan['status'],
                    'name' => $plan['name'], 'reassigned' => $plan['reassigned'], 'cents' => $plan['cents'],
                    'reassigned_on' => (bool) $tenant?->twilioReassigned(),
                    'reassigned_after_days' => (int) config('piu.phone_checks.reassigned_after_days'),
                    'has_tracerfy' => $tenant?->tracerfyKey() !== null,
                    'has_twilio' => $tenant?->twilioCredentials() !== null,
                    'dnc_recheck_days' => (int) config('piu.phone_checks.dnc_recheck_days'),
                    'recheck_days' => (int) config('piu.phone_checks.recheck_days'),
                    'running' => PhoneChecks::running($area),
                    'last' => PhoneChecks::status($area) ?: null,
                ];
            })() : null,
        ]);
    }

    /** The ZeroBounce credit balance, for the confirm box. Reads only; spends nothing. */
    public function zerobounceBalance(string $id): JsonResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('owners', $area);
        $key = Tenant::query()->find($area->tenant_id)?->zerobounceKey();
        if ($key === null) {
            return response()->json(['balance' => null, 'error' => 'No ZeroBounce API key is saved for this company.']);
        }
        try {
            return response()->json(['balance' => (new ZeroBounceClient($key))->balance(), 'error' => null]);
        } catch (\Throwable $e) {
            return response()->json(['balance' => null, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** Office pressed Confirm on "Check emails". $emails is the count the confirm box showed. SPENDS CREDITS (in the job). */
    public function checkEmails(Request $request, EmailChecks $checks, string $id): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('owners', $area);
        $data = $request->validate(['emails' => ['required', 'integer', 'min:1']]);
        try {
            $n = $checks->start($area, (int) $data['emails']);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['check' => $e->getMessage()]);
        }

        return back()->with('success', "Checking {$n} ".($n === 1 ? 'email' : 'emails').' with ZeroBounce. Refresh in a minute or two to see the results.');
    }

    /** Office pressed Confirm on "Check phones". $phones is the count the confirm box showed. SPENDS CREDITS AND MONEY (in the job). */
    public function checkPhones(Request $request, PhoneChecks $checks, string $id): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('owners', $area);
        $data = $request->validate(['phones' => ['required', 'integer', 'min:1']]);
        try {
            $n = $checks->start($area, (int) $data['phones']);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['phones' => $e->getMessage()]);
        }

        return back()->with('success', "Checking {$n} ".($n === 1 ? 'phone' : 'phones').' (Do Not Call first, then line type). Tracerfy usually takes a few minutes; refresh to see the results.');
    }

    /**
     * Tags for one phone on Review owner names.
     *
     * @param  array<string, mixed>|null  $c
     * @return list<array{label: string, tone: string}>
     */
    private static function phoneTags(?array $c, ?string $nameMatch = null): array
    {
        if ($c === null) {
            return [];
        }
        $tags = [];
        if (is_array($c['dnc'] ?? null)) {
            $d = $c['dnc'];
            if (($d['clean'] ?? true) === false) {
                $why = array_filter([
                    ($d['national'] ?? false) ? 'national list' : null,
                    ($d['state'] ?? false) ? 'state list'.(filled($d['states'] ?? null) ? ' ('.$d['states'].')' : '') : null,
                    ($d['litigator'] ?? false) ? 'known litigator' : null,
                ]);
                $tags[] = ['label' => 'Do not call'.($why ? ': '.implode(', ', $why) : ''), 'tone' => 'bad'];
            } else {
                $tags[] = ['label' => 'Not on DNC', 'tone' => 'good'];
            }
        }
        if (is_array($c['line'] ?? null)) {
            $l = $c['line'];
            if (($l['valid'] ?? true) === false) {
                $tags[] = ['label' => 'Not a working number', 'tone' => 'bad'];
            } else {
                $type = match ($l['type'] ?? null) {
                    'mobile' => 'Mobile', 'landline' => 'Landline', 'fixedVoip' => 'Home VoIP', 'nonFixedVoip' => 'App number (VoIP)',
                    'tollFree' => 'Toll-free', 'personal' => 'Personal number', 'pager' => 'Pager', 'voicemail' => 'Voicemail only',
                    null => 'Type unknown', default => ucfirst((string) $l['type']),
                };
                $carrier = filled($l['carrier'] ?? null) ? ' · '.$l['carrier'] : '';
                $tags[] = ['label' => $type.$carrier, 'tone' => in_array($l['type'] ?? null, ['mobile', 'landline', 'fixedVoip'], true) ? 'good' : 'maybe'];
            }
        }
        if (is_array($c['status'] ?? null)) {
            $tags[] = match ($c['status']['status'] ?? 'unknown') {
                'active', 'reachable' => ['label' => 'Active', 'tone' => 'good'],
                'inactive' => ['label' => 'Disconnected', 'tone' => 'bad'],
                'unreachable' => ['label' => 'Unreachable now', 'tone' => 'maybe'],
                default => ['label' => 'Status unknown', 'tone' => 'maybe'],
            };
        }
        if (is_array($c['name'] ?? null)) {
            $n = $c['name'];
            $tags[] = match ($nameMatch) {
                'full', 'last' => ['label' => 'Name matches'.($nameMatch === 'last' ? ' (last name)' : ''), 'tone' => 'good'],
                'other' => ['label' => 'Name on line: '.HomeOwner::titleCase((string) $n['name']), 'tone' => 'bad'],
                default => ['label' => filled($n['name'] ?? null) ? 'Caller name: '.HomeOwner::titleCase((string) $n['name']) : 'No caller name', 'tone' => 'maybe'],
            };
            if (($n['type'] ?? null) === 'business') {
                $tags[] = ['label' => 'Business line', 'tone' => 'maybe'];
            }
        }
        if (is_array($c['reassigned'] ?? null)) {
            $since = CarbonImmutable::parse((string) $c['reassigned']['since'])->format('M j, Y');
            $tags[] = match ($c['reassigned']['answer'] ?? null) {
                'yes' => ['label' => 'Reassigned since '.$since, 'tone' => 'bad'],
                'no' => ['label' => 'Not reassigned since '.$since, 'tone' => 'good'],
                default => ['label' => 'No reassigned data', 'tone' => 'maybe'],
            };
        }

        return $tags;
    }

    /** @param  array<string, mixed>|null  $c */
    private static function checkLabel(?array $c): ?array
    {
        if ($c === null) {
            return null;
        }
        $status = (string) ($c['status'] ?? 'unknown');
        $used = match ((string) ($c['active_in_days'] ?? '')) {
            '30' => 'used in the last 30 days', '60' => 'used in the last 60 days', '90' => 'used in the last 90 days',
            '180' => 'used in the last 6 months', '365' => 'used in the last year', '365+' => 'not used in over a year',
            default => null,
        };
        $label = match ($status) {
            'valid' => 'Valid', 'invalid' => 'Invalid', 'catch-all' => 'Catch-all', 'unknown' => 'Unknown',
            'spamtrap' => 'Spam trap', 'abuse' => 'Complainer', 'do_not_mail' => 'Do not mail', default => ucfirst($status),
        };

        return [
            'status' => $status,
            'label' => $used !== null ? "{$label} · {$used}" : $label,
            'tone' => match (true) {
                in_array($status, ZeroBounceClient::BAD, true) => 'bad',
                $status === 'valid' => 'good',
                default => 'maybe',
            },
        ];
    }

    /**
     * Correct one home's owner: the name and a second owner, which phones and
     * emails to keep (and add), and which two phones and one email go to Joby.
     * A re-trace keeps all of it.
     */
    public function edit(Request $request, TracerfyCsv $csv, string $id, string $parcelId): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('owners', $area);
        $row = collect($csv->rows($area))->firstWhere('piu_parcel_id', $parcelId);
        abort_if($row === null, 404);
        $owner = HomeOwner::query()->where('parcel_id', $parcelId)->firstOrFail();

        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'second_first_name' => ['nullable', 'string', 'max:80'],
            'second_last_name' => ['nullable', 'string', 'max:80'],
            'phones' => ['present', 'array', 'max:20'],
            'phones.*.number' => ['required', 'string', 'max:30'],
            'phones.*.type' => ['nullable', 'string', 'max:20'],
            'phones.*.keep' => ['required', 'boolean'],
            'emails' => ['present', 'array', 'max:20'],
            'emails.*.email' => ['required', 'string', 'email', 'max:255'],
            'emails.*.keep' => ['required', 'boolean'],
            'joby_phone' => ['nullable', 'string', 'max:30'],
            'joby_phone_2' => ['nullable', 'string', 'max:30'],
            'joby_email' => ['nullable', 'string', 'max:255'],
        ]);
        $first = trim((string) ($data['first_name'] ?? ''));
        $last = trim((string) ($data['last_name'] ?? ''));
        if ($first === '' && $last === '') {
            return back()->withErrors(['owner' => 'Give the owner a first or last name.']);
        }

        $phones = $dropPhones = [];
        foreach ($data['phones'] as $p) {
            $n = TracerfyCsv::phone($p['number']);
            if ($n === null) {
                return back()->withErrors(['owner' => "{$p['number']} is not a 10-digit phone number."]);
            }
            if (! isset($phones[$n])) {
                $phones[$n] = ['number' => $n, 'type' => strtolower(trim((string) ($p['type'] ?? ''))) ?: 'added'];
                if (! $p['keep']) {
                    $dropPhones[] = $n;
                }
            }
        }
        $emails = $dropEmails = [];
        foreach ($data['emails'] as $e) {
            $address = strtolower(trim($e['email']));
            if (! in_array($address, $emails, true)) {
                $emails[] = $address;
                if (! $e['keep']) {
                    $dropEmails[] = $address;
                }
            }
        }
        $jobyPhone = TracerfyCsv::phone($data['joby_phone'] ?? null);
        $jobyPhone2 = TracerfyCsv::phone($data['joby_phone_2'] ?? null);
        $kept = fn (?string $n) => $n !== null && isset($phones[$n]) && ! in_array($n, $dropPhones, true);
        $first2 = trim((string) ($data['second_first_name'] ?? ''));
        $last2 = trim((string) ($data['second_last_name'] ?? ''));
        if ($first2 === '' && $last2 !== '') {
            return back()->withErrors(['owner' => 'Give the second owner a first name, or leave both boxes empty.']);
        }
        $jobyEmail = strtolower(trim((string) ($data['joby_email'] ?? ''))) ?: null;

        $owner->forceFill([
            'first_name' => $first === '' ? null : $first,
            'last_name' => $last === '' ? null : $last,
            'phones' => array_values($phones),
            'emails' => $emails,
            'dropped' => ['phones' => $dropPhones, 'emails' => $dropEmails],
            'second_first_name' => $first2 === '' ? null : $first2,
            'second_last_name' => $last2 === '' ? null : $last2,
            'joby_phone' => $kept($jobyPhone) ? $jobyPhone : null,
            'joby_phone_2' => $kept($jobyPhone2) && $jobyPhone2 !== $jobyPhone ? $jobyPhone2 : null,
            'joby_email' => $jobyEmail !== null && in_array($jobyEmail, $emails, true) && ! in_array($jobyEmail, $dropEmails, true) ? $jobyEmail : null,
            'edited_at' => now(),
            'edited_by' => $request->user()->id,
        ]);
        // Leaving the best-ranked email chosen is not a pick, so a later email check can still move it.
        $picked = $owner->joby_email;
        $owner->joby_email = null;
        $owner->joby_email = $picked !== null && $picked !== $owner->jobyEmail() ? $picked : null;
        $owner->save();
        CheckJobyNames::dispatch($area->tenant_id, [$parcelId]);

        return back()->with('success', "Saved the owner of {$row['address']}.");
    }

    /**
     * Save the review: every named home in the area is approved if ticked and
     * set aside if not. Homes outside this area are never touched.
     */
    public function update(Request $request, TracerfyCsv $csv, string $id): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('owners', $area);
        $data = $request->validate(['approved' => ['present', 'array'], 'approved.*' => ['string']]);

        $ids = array_column($csv->rows($area), 'piu_parcel_id');
        $approved = array_values(array_intersect($ids, $data['approved']));
        $stamp = ['reviewed_at' => now(), 'reviewed_by' => $request->user()->id];

        $yes = HomeOwner::query()->whereIn('parcel_id', $approved)->update(['review_status' => HomeOwner::APPROVED] + $stamp);
        $no = HomeOwner::query()->whereIn('parcel_id', array_diff($ids, $approved))
            ->where('review_status', '!=', HomeOwner::REJECTED)->update(['review_status' => HomeOwner::REJECTED] + $stamp);

        return redirect()->route('target-areas.show', $area->id)
            ->with('success', "Owner names approved for {$yes} homes".($no > 0 ? ", {$no} set aside (they mail as Current Resident)" : '').'.');
    }
}
