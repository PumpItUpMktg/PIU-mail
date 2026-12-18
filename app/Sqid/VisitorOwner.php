<?php

namespace App\Sqid;

use App\Models\HomeOwner;
use App\Models\Parcel;
use App\Models\SqidEvent;
use App\Owners\TracerfyCsv;

/**
 * Owner decision 2026-12-18 ("make sure to include website visitors home and
 * info for potential mailing"): what SQID told us about a visitor (name,
 * emails, mobile phone) goes into the owner record of the home they were
 * matched to, so the postcard can carry their name and the Joby lead their
 * phone and email. Nothing is bought for it.
 *
 * Like a Tracerfy name, a new name waits on Review owner names before it is
 * used. A home that already has an owner record keeps its name (Tracerfy's or
 * a person's) and only gains the phones and emails it didn't have. A home
 * under a Daniel's Law notice gets nothing.
 */
final class VisitorOwner
{
    public const SOURCE = 'sqid';

    public function save(SqidEvent $event): ?HomeOwner
    {
        if ($event->parcel_id === null || $event->sandbox || $event->isTestSample()) {
            return null;
        }
        if (TracerfyCsv::danielsLawParcels($event->tenant_id, [$event->parcel_id]) !== []) {
            return null;
        }
        $parcel = Parcel::query()->find($event->parcel_id);
        if ($parcel === null) {
            return null;
        }

        $name = (new VisitorRecord((array) ($event->identity ?? [])))->name()
            ?? (new VisitorRecord((array) ($event->payload['data'] ?? [])))->name();
        $phone = TracerfyCsv::phone($event->mobile_phone);
        $phones = $phone === null ? [] : [['number' => $phone, 'type' => 'mobile']];
        $emails = array_values(array_filter($event->emails(), fn (string $e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
        if ($name === null && $phones === [] && $emails === []) {
            return null;
        }

        $owner = HomeOwner::withoutGlobalScopes()->where('tenant_id', $event->tenant_id)->where('parcel_id', $event->parcel_id)->first();
        if ($owner === null) {
            return HomeOwner::withoutGlobalScopes()->create([
                'tenant_id' => $event->tenant_id,
                'parcel_id' => $event->parcel_id,
                'target_area_id' => $event->target_area_id,
                'first_name' => $name['first'] ?? null,
                'last_name' => $name['last'] ?? null,
                // The visitor's home is where SQID placed them, so their mail goes there.
                'mail_address' => $parcel->site_address,
                'mail_city' => $parcel->municipality === null ? null : mb_substr((string) $parcel->municipality, 0, 80),
                'mail_state' => $parcel->state,
                'mail_zip' => $parcel->site_zip,
                'primary_phone' => $phone,
                'primary_phone_type' => $phone === null ? null : 'mobile',
                'phones' => $phones,
                'emails' => $emails,
                'source' => self::SOURCE,
                'traced_at' => $event->received_at ?? now(),
                'review_status' => HomeOwner::PENDING,
            ]);
        }

        $known = array_column((array) $owner->phones, 'number');
        $newPhones = array_values(array_filter($phones, fn ($p) => ! in_array($p['number'], $known, true)));
        $newEmails = array_values(array_diff($emails, (array) $owner->emails));
        $values = [];
        if ($newPhones !== []) {
            $values['phones'] = array_merge((array) $owner->phones, $newPhones);
            if ($owner->primary_phone === null) {
                $values['primary_phone'] = $phone;
                $values['primary_phone_type'] = 'mobile';
            }
        }
        if ($newEmails !== []) {
            $values['emails'] = array_merge((array) $owner->emails, $newEmails);
        }
        // A record with no name (a Tracerfy miss kept for its phones) takes the visitor's, to be reviewed.
        if ($owner->fullName() === null && $owner->edited_at === null && $name !== null) {
            $values += ['first_name' => $name['first'], 'last_name' => $name['last'], 'review_status' => HomeOwner::PENDING, 'reviewed_at' => null, 'reviewed_by' => null];
        }
        if ($values !== []) {
            $owner->forceFill($values)->save();
        }

        return $owner;
    }
}
