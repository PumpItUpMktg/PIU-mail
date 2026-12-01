<?php

namespace App\Lob;

use App\Enums\SuppressionReason;
use App\Models\MailingRecipient;
use App\Models\Parcel;
use App\Models\Suppression;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Applies Lob webhook events to our postcards.
 *
 * - Each Lob event is applied once (lob_events.event_id is unique).
 * - Tracking only moves forward (a late "in transit" never overwrites
 *   "processed for delivery"); "returned to sender" always wins.
 * - Returned mail puts the home on the company's do-not-mail list for a year
 *   (reason "returned mail"): a "Current Resident" card coming back usually
 *   means a vacant or unmailable home. Office can remove it.
 */
final class LobTracking
{
    /** Milestones in order; Lob event "postcard.<name>". */
    public const MILESTONES = ['mailed', 'in_transit', 'in_local_area', 'processed_for_delivery', 're-routed', 'returned_to_sender'];

    public const LABELS = [
        'mailed' => 'Mailed',
        'in_transit' => 'In transit',
        'in_local_area' => 'In local area',
        'processed_for_delivery' => 'Out for delivery',
        're-routed' => 'Re-routed',
        'returned_to_sender' => 'Returned',
    ];

    public const RETURNED_SUPPRESSION_DAYS = 365;

    /**
     * @param  array<string, mixed>  $event  Lob's event JSON
     * @return string what happened (for the response / logs)
     */
    public function apply(array $event): string
    {
        $eventId = (string) data_get($event, 'id');
        $type = (string) data_get($event, 'event_type.id');
        $lobId = (string) (data_get($event, 'body.id') ?: data_get($event, 'reference_id'));
        if ($eventId === '' || $type === '') {
            return 'ignored: not a Lob event';
        }

        return DB::transaction(function () use ($event, $eventId, $type, $lobId) {
            $inserted = DB::table('lob_events')->insertOrIgnore([
                'event_id' => $eventId, 'event_type' => $type, 'lob_id' => $lobId ?: null,
                'occurred_at' => $this->time(data_get($event, 'date_created')), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return 'duplicate';
            }

            $r = $lobId !== '' ? MailingRecipient::where('lob_postcard_id', $lobId)->lockForUpdate()->first() : null;
            if ($r === null) {
                return 'ignored: not one of our postcards';
            }
            DB::table('lob_events')->where('event_id', $eventId)->update(['matched' => true]);

            $milestone = str_starts_with($type, 'postcard.') ? substr($type, 9) : null;
            if (! in_array($milestone, self::MILESTONES, true)) {
                return "recorded {$type}";
            }

            $current = array_search($r->tracking_status, self::MILESTONES, true);
            $next = array_search($milestone, self::MILESTONES, true);
            $returned = $milestone === 'returned_to_sender';
            if (! $returned && $current !== false && $next <= $current) {
                return "kept {$r->tracking_status}";
            }

            $r->update(['tracking_status' => $milestone, 'tracking_at' => $this->time(data_get($event, 'date_created')) ?? now()]);
            if ($returned) {
                $this->suppressReturned($r);
            }

            return "tracking {$milestone}";
        });
    }

    private function suppressReturned(MailingRecipient $r): void
    {
        $exists = Suppression::withoutGlobalScopes()->where('tenant_id', $r->tenant_id)->where('parcel_id', $r->parcel_id)
            ->where('reason', SuppressionReason::ReturnedMail)->whereNull('deleted_at')->exists();
        $parcel = Parcel::find($r->parcel_id);
        if ($exists || $parcel === null) {
            return;
        }

        Suppression::withoutGlobalScopes()->create([
            'tenant_id' => $r->tenant_id,
            'parcel_id' => $parcel->id,
            'address' => (string) $parcel->site_address,
            'address_key' => Suppression::keyFor($parcel->site_address, $parcel->site_zip) ?? '',
            'reason' => SuppressionReason::ReturnedMail,
            'note' => 'Returned to sender (Lob)',
            'expires_on' => now()->addDays(self::RETURNED_SUPPRESSION_DAYS)->toDateString(),
            'source' => 'lob',
        ]);
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
