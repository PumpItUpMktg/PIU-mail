<?php

namespace App\Jobs;

use App\Joby\JobyClient;
use App\Models\HomeOwner;
use App\Models\Mailing;
use App\Models\Parcel;
use App\Models\SmsConsent;
use App\Models\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

/**
 * Puts a phone's text-in choice on its Joby leads (owner decision 2026-12-15):
 * every lead with that phone gets the LEAD custom field ok_to_text = Yes (or
 * No after a stop). A phone with no lead that opted in gets a new lead, source
 * "Text-in", with the mailed home's address when the phone matched one (Joby
 * links it to an existing client with the same phone). Reads the consent's
 * status when it runs, so the newest choice always wins.
 */
class SyncTextInToJoby implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $consentId) {}

    public function handle(): void
    {
        $consent = SmsConsent::withoutGlobalScopes()->find($this->consentId);
        if ($consent === null) {
            return;
        }
        $tenant = Tenant::findOrFail($consent->tenant_id);
        $key = $tenant->jobyKey();
        if ($key === null) {
            $consent->forceFill(['joby_error' => "{$tenant->name} has no Joby key."])->save();

            return;
        }
        $client = new JobyClient($key);
        $cfg = (array) config('piu.sms.joby');
        $value = $consent->isOptedIn() ? (string) $cfg['yes'] : (string) $cfg['no'];

        try {
            $ids = $client->leadIdsByPhone($consent->phone);
            if ($ids === [] && $consent->joby_lead_id !== null) {
                $ids = [$consent->joby_lead_id];   // made by an earlier run
            }
            if ($ids === [] && $consent->isOptedIn()) {
                $made = $client->createLead($this->newLead($consent, $tenant, (string) $cfg['field'], $value));
                if ($made['id'] === null) {
                    throw new RuntimeException('Joby made no lead.');
                }
                $consent->forceFill(['joby_lead_id' => $made['id']])->save();
                $ids = $made['existing'] ? [$made['id']] : [];   // a new lead already has the field
            }
            foreach (array_slice($ids, 0, 20) as $id) {
                $client->setLeadFields($id, [(string) $cfg['field'] => $value]);
            }
            $consent->forceFill(['joby_lead_id' => $consent->joby_lead_id ?? ($ids[0] ?? null), 'joby_synced_at' => now(), 'joby_error' => null])->save();
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 500);
            $consent->forceFill(['joby_error' => $message])->save();
            // A refused key or bad request fails the same way every time; anything else is tried again.
            if (preg_match('/HTTP 4(?!29)\d\d\b/', $message)) {
                $this->fail($e);

                return;
            }
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function newLead(SmsConsent $consent, Tenant $tenant, string $field, string $value): array
    {
        $owner = $consent->home_owner_id ? HomeOwner::withoutGlobalScopes()->find($consent->home_owner_id) : null;
        $parcel = $consent->parcel_id ? Parcel::query()->find($consent->parcel_id) : null;
        $mailing = $consent->mailing_id ? Mailing::withoutGlobalScopes()->find($consent->mailing_id) : null;
        $source = (string) config('piu.sms.joby.source');
        $fieldKeys = (array) config('piu.joby.neighbors.lead_fields');
        $date = ($consent->opted_in_at ?? now())->timezone((string) config('piu.timezone'))->format('M j, Y g:i A');
        $number = (string) $tenant->sms_number;

        $names = $owner !== null && $owner->isApproved() ? $owner->nameParts() : [null, null];
        $note = "Texted the postcard keyword to {$number} on {$date} and agreed to get texts."
            .($mailing ? " Mailing: {$mailing->name}." : '')
            .($parcel === null ? ' The phone did not match a mailed home.' : '');

        return array_filter([
            'first_name' => $names[0] ?: null,
            'last_name' => $names[1] ?: null,
            'phone' => $consent->phone,
            'address' => $parcel?->site_address,
            'city' => $parcel ? SendPostcard::townName((string) $parcel->municipality) : null,
            'state' => $parcel?->state,
            'postal_code' => $parcel?->site_zip,
            'job_source' => $source,
            'ad_source' => $source,
            'notes_internal' => $note,
            'custom_fields' => array_filter([
                $field => $value,
                ($fieldKeys['neighbor'] ?? '') => $mailing?->name,
                ($fieldKeys['mail_date'] ?? '') => $mailing?->mail_date?->toDateString(),
            ], fn ($v, $k) => $k !== '' && filled($v), ARRAY_FILTER_USE_BOTH),
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }
}
