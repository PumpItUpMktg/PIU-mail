<?php

namespace App\Joby;

use App\Jobs\SendPostcard;
use App\Models\HomeOwner;
use App\Models\JobyJob;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\Parcel;
use App\Models\Suppression;
use App\Models\TargetArea;
use App\Models\Tenant;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Adds the mailed neighbors of one mailing to Joby as LEADS (owner decision
 * 2026-12-12: "Leads, we will follow up"), each with the owner's name, primary
 * phone, first email and the home's address, lead source "Neighbor mailer".
 * Each lead also gets five LEAD custom fields (keys the owner made in Joby):
 * the mailing, the technician, the original customer ("Name,
 * street, Job 1234", so same-name customers can't be confused), the mail date
 * and the product (the original job's type). The same text also goes in the
 * lead's internal note, in case Joby doesn't take the fields.
 *
 * Skips homes with no owner name, no phone and no email, homes that already
 * are Joby customers, and homes already added. Runs only when Office presses
 * "Add to Joby"; never for a test-mode mailing.
 */
final class NeighborPush
{
    /** @return array<string, mixed> */
    public function run(Mailing $mailing): array
    {
        if ($mailing->test_mode) {
            throw new InvalidArgumentException('Test-mode mailings were never mailed, so their homes are not added to Joby.');
        }
        $tenant = Tenant::findOrFail($mailing->tenant_id);
        $key = $tenant->jobyKey();
        if ($key === null) {
            throw new InvalidArgumentException("{$tenant->name} has no Joby key.");
        }
        $client = new JobyClient($key);
        $area = TargetArea::withoutGlobalScopes()->findOrFail($mailing->target_area_id);
        [$technician, $customer, $product] = $this->origin($area, $client);
        $fieldKeys = array_filter((array) config('piu.joby.neighbors.lead_fields'));
        $source = (string) config('piu.joby.neighbors.source', 'Neighbor mailer');
        $mailDate = $mailing->mail_date?->toDateString();

        $recipients = MailingRecipient::query()->where('mailing_id', $mailing->id)->where('status', MailingRecipient::SUBMITTED)->get();
        $parcels = Parcel::query()->whereIn('id', $recipients->pluck('parcel_id'))->get()->keyBy('id');
        $owners = HomeOwner::withoutGlobalScopes()->where('tenant_id', $mailing->tenant_id)->whereIn('parcel_id', $recipients->pluck('parcel_id'))->get()->keyBy('parcel_id');
        // Already a Joby customer: decided by the home's address (matched parcel or the
        // normalized street + ZIP), never by name, since names repeat across homes.
        $keys = $parcels->mapWithKeys(fn (Parcel $p) => [$p->id => Suppression::keyFor($p->site_address, $p->site_zip)])->filter();
        $jobs = JobyJob::withoutGlobalScopes()->where('tenant_id', $mailing->tenant_id)->where('neighbor_lead', false)
            ->where(fn ($q) => $q->whereIn('parcel_id', $recipients->pluck('parcel_id'))->orWhereIn('address_key', $keys->values()->unique()->all()))
            ->get(['parcel_id', 'address_key']);
        $customers = $jobs->pluck('parcel_id')->filter()
            ->merge($keys->filter(fn ($k) => $jobs->contains('address_key', $k))->keys())->flip();

        $s = ['added' => 0, 'linked' => 0, 'already' => 0, 'customer' => 0, 'no_name' => 0, 'not_approved' => 0, 'no_contact' => 0, 'failed' => 0,
            'custom_fields_kept' => null, 'error' => null];
        $tags = array_filter([
            $fieldKeys['neighbor'] ?? '' => $mailing->name,
            $fieldKeys['technician'] ?? '' => $technician,
            $fieldKeys['customer'] ?? '' => $customer,
            $fieldKeys['mail_date'] ?? '' => $mailDate,
            $fieldKeys['product'] ?? '' => $product,
        ], fn ($v, $k) => $k !== '' && $v !== null && $v !== '', ARRAY_FILTER_USE_BOTH);

        foreach ($recipients as $r) {
            $owner = $owners[$r->parcel_id] ?? null;
            $parcel = $parcels[$r->parcel_id] ?? null;
            if ($owner?->joby_lead_id !== null) {
                $s['already']++;

                continue;
            }
            if (isset($customers[$r->parcel_id])) {
                $s['customer']++;

                continue;
            }
            if ($owner === null || $parcel === null || $owner->fullName() === null) {
                $s['no_name']++;

                continue;
            }
            if (! $owner->isApproved()) {
                $s['not_approved']++;

                continue;
            }
            $phone = $owner->jobyPhone();
            $phone2 = $owner->jobyPhone2();
            $email = $owner->jobyEmail();
            if ($phone === null && $email === null) {
                $s['no_contact']++;

                continue;
            }

            $note = trim("Neighbor mailer {$mailing->name}, mailed {$mailDate}."
                .($technician ? " Technician: {$technician}." : '')
                .($customer ? " Original customer: {$customer}." : '')
                .($product ? " Product: {$product}." : ''));
            // Joby takes two phones and one email: the others kept on the review page go in the note.
            // Do Not Call numbers are never sent to Joby, not even in the note.
            $morePhones = array_values(array_filter(array_diff(array_column($owner->keptPhones(), 'number'), [$phone, $phone2]), fn ($n) => ! $owner->isDoNotCall($n)));
            $moreEmails = array_values(array_diff($owner->keptEmails(), [$email]));
            $note .= ($morePhones ? ' Other phones: '.implode(', ', $morePhones).'.' : '')
                .($moreEmails ? ' Other emails: '.implode(', ', $moreEmails).'.' : '');

            try {
                $res = $client->createLead(array_filter([
                    // Both owners, as on the postcard: "John & Jane" + "Smith".
                    'first_name' => $owner->nameParts()[0] ?: null,
                    'last_name' => $owner->nameParts()[1] ?: null,
                    'phone' => $phone,
                    'second_phone' => $phone2,
                    'email' => $email,
                    'address' => (string) $parcel->site_address,
                    'city' => $r->postal_city ?: ($owner->livesAt($parcel) && $owner->mail_city ? $owner->mail_city : SendPostcard::townName((string) $parcel->municipality)),
                    'state' => $parcel->state ?: 'NJ',
                    'postal_code' => (string) $parcel->site_zip,
                    'job_source' => $source,
                    'ad_source' => $source,
                    'notes_internal' => $note,
                    'custom_fields' => $tags,
                ], fn ($v) => $v !== null && $v !== '' && $v !== []));
            } catch (Throwable $e) {
                $message = mb_substr($e->getMessage(), 0, 300);
                // A key that can't create leads (or isn't valid) fails every home the same way: stop.
                if (preg_match('/HTTP (401|403)\b/', $message)) {
                    $s['error'] = $message;
                    break;
                }
                $owner->forceFill(['joby_push_error' => $message])->save();
                $s['failed']++;

                continue;
            }

            $owner->forceFill(['joby_lead_id' => $res['id'], 'joby_pushed_at' => now(), 'joby_push_error' => null])->save();
            $res['existing'] ? $s['linked']++ : $s['added']++;

            // Joby answers with the new lead's custom fields; an existing open lead keeps its own.
            if ($tags !== [] && ! $res['existing']) {
                $s['custom_fields_kept'] ??= array_diff(array_keys($tags), self::fieldNames($res['custom_fields'])) === [];
            }
        }

        $mailing->forceFill(['joby_pushed_at' => now(), 'joby_push_summary' => $s])->save();

        return $s;
    }

    /** "12 NORTH MAIN STREET" -> "12 North Main Street" (street line only, no town). */
    private static function street(string $address): string
    {
        $line = trim(explode(',', $address)[0]);

        return $line === mb_strtoupper($line) ? mb_convert_case(mb_strtolower($line), MB_CASE_TITLE) : $line;
    }

    /**
     * The custom-field names Joby sent back: a {name: value} map per its API
     * docs, or a list of {name|key|label, value} entries.
     *
     * @param  array<mixed>  $fields
     * @return list<string>
     */
    private static function fieldNames(array $fields): array
    {
        $names = [];
        foreach ($fields as $k => $v) {
            $names[] = is_int($k) && is_array($v) ? (string) ($v['name'] ?? $v['key'] ?? $v['label'] ?? '') : (string) $k;
        }

        return $names;
    }

    /**
     * The technician and the original customer of the area's seed: the Joby
     * job it was made from (read from Joby now, kept only on the lead), else
     * the person who made the area.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string} technician, customer, product
     */
    private function origin(TargetArea $area, JobyClient $client): array
    {
        $job = filled($area->joby_job_id) ? JobyJob::withoutGlobalScopes()->where('tenant_id', $area->tenant_id)->find($area->joby_job_id) : null;
        if ($job !== null) {
            try {
                $lead = $client->lead((string) $job->joby_lead_id);
            } catch (RuntimeException $e) {
                throw new RuntimeException('Could not read the original Joby job: '.$e->getMessage());
            }
            $name = JobyClient::clientName($lead);
            $tech = trim((string) ($lead['primary_field_worker_name'] ?? ''));
            // "Pat Origin, 12 N Main St, Job 1001": name, street and job number, so two
            // customers with the same name can't be confused (owner convention 2026-12-12).
            $customer = implode(', ', array_filter([
                trim(($name['first'] ?? '').' '.($name['last'] ?? '')),
                self::street((string) ($lead['address'] ?? $job->address ?? $area->seed_address ?? '')),
                ($number = $lead['lead_number'] ?? $job->lead_number) ? "Job {$number}" : null,
            ], fn ($v) => $v !== null && $v !== ''));

            // The product is the original job's type ("Sump Pump Install"); Joby's
            // line items aren't synced.
            $product = trim((string) ($lead['job_type'] ?? $job->job_type ?? ''));

            return [$tech !== '' ? mb_substr($tech, 0, 80) : null, $customer !== '' ? mb_substr($customer, 0, 200) : null,
                $product !== '' ? mb_substr($product, 0, 120) : null];
        }

        return [User::find($area->created_by)?->name, null, null];
    }
}
