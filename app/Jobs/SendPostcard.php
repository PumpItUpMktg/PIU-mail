<?php

namespace App\Jobs;

use App\Enums\MailingStatus;
use App\Lob\LobClient;
use App\Lob\LobException;
use App\Models\County;
use App\Models\HomeOwner;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\Parcel;
use App\Models\PostcardDesign;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * One home: check the address with Lob, then create the postcard, addressed
 * "Jane Smith or Current Resident" when the company has a fresh owner name for
 * a home the owner lives in (HomeOwner::addresseeFor), else "Current Resident". Carries only the recipient row id. Idempotent: a recipient that
 * is no longer pending is skipped, and Lob gets an Idempotency-Key per
 * recipient, so a retry never mails a home twice.
 */
class SendPostcard implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $recipientId) {}

    public function handle(LobClient $lob): void
    {
        $r = MailingRecipient::find($this->recipientId);
        if ($r === null || $r->status !== MailingRecipient::PENDING) {
            return;
        }
        $mailing = Mailing::withoutGlobalScopes()->find($r->mailing_id);
        if ($mailing === null || $mailing->status === MailingStatus::Cancelled) {
            $r->update(['status' => MailingRecipient::CANCELLED]);

            return;
        }
        $parcel = Parcel::find($r->parcel_id);
        // A county switched off after this mailing was booked: never send there.
        if ($parcel !== null && in_array($parcel->county, County::mailingDisabledKeys(), true)) {
            $this->finish($r, ['status' => MailingRecipient::CANCELLED, 'error' => 'Mailing is switched off for this county.']);

            return;
        }
        $design = PostcardDesign::withoutGlobalScopes()->find($mailing->postcard_design_id);
        $r->increment('attempts');

        if ($parcel === null || $design === null || blank($parcel->site_address) || blank($parcel->site_zip)) {
            $this->finish($r, ['status' => MailingRecipient::FAILED, 'error' => 'No street address or ZIP on file for this home.']);

            return;
        }

        try {
            $owner = HomeOwner::withoutGlobalScopes()->where('tenant_id', $r->tenant_id)->where('parcel_id', $parcel->id)->first();
            $name = HomeOwner::addresseeFor($owner, $parcel);
            $r->update(['addressee' => $name]);
            $to = $this->addressee($lob, $r, $parcel, $mailing->test_mode, $name);
            if ($to === null) {
                return; // undeliverable, already recorded
            }

            $postcard = $lob->createPostcard([
                'description' => $mailing->name,
                'to' => $to,
                'front' => $design->artwork('front'),
                'back' => $design->artwork('back'),
                'size' => $mailing->size->value,
                'mail_type' => $mailing->mail_type,
                'use_type' => 'marketing',
                'metadata' => ['mailing' => $mailing->name, 'recipient' => (string) $r->id],
            ] + array_filter(['merge_variables' => $design->mergeVariables($parcel->site_address)]), 'piu-recipient-'.$r->id);
        } catch (LobException $e) {
            if ($e->transient && $this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 1800);

                return;
            }
            $this->finish($r, ['status' => MailingRecipient::FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)]);

            return;
        }

        $this->finish($r, [
            'status' => MailingRecipient::SUBMITTED,
            'lob_postcard_id' => $postcard['id'],
            'expected_delivery_date' => $postcard['expected_delivery_date'],
            'error' => null,
        ]);
    }

    /**
     * The name line + the street address, checked with Lob first. Live:
     * Lob's standardized address and postal city; undeliverable homes are not
     * mailed. Test mode: Lob's answers are simulated, so they are recorded but
     * never stop a postcard, and our own address is used.
     *
     * @return array<string, string>|null
     */
    private function addressee(LobClient $lob, MailingRecipient $r, Parcel $parcel, bool $testMode, string $name = 'Current Resident'): ?array
    {
        $street = strtoupper(trim((string) $parcel->site_address));
        try {
            $check = $lob->verify($street, (string) $parcel->site_zip, null, $parcel->state ?: 'NJ');
        } catch (LobException $e) {
            if (! $testMode || $e->transient) {
                throw $e;
            }
            // Test keys only answer Lob's sample inputs; a refusal there must not stop a test send.
            $check = ['deliverability' => 'test_mode', 'primary_line' => '', 'secondary_line' => '', 'city' => '', 'state' => '', 'zip' => '', 'zip_plus4' => ''];
        }
        $r->update(['deliverability' => $check['deliverability'] ?: null,
            'zip_code_type' => ($check['zip_code_type'] ?? '') ?: null, 'record_type' => ($check['record_type'] ?? '') ?: null,
            'carrier_route_type' => ($check['carrier_route_type'] ?? '') ?: null]);

        if (! $testMode) {
            if ($check['deliverability'] === 'undeliverable' || $check['primary_line'] === '') {
                $this->finish($r, ['status' => MailingRecipient::UNDELIVERABLE, 'error' => 'Lob/USPS: address is not deliverable.']);

                return null;
            }
            if (MailingRecipient::noDoorDelivery($check)) {
                $this->finish($r, ['status' => MailingRecipient::NO_DOOR,
                    'error' => 'Lob/USPS: no delivery to the door here (PO Box-only ZIP or PO Box delivery), so it was held and not mailed.']);

                return null;
            }

            $r->update(['postal_city' => $check['city'], 'zip_plus4' => $check['zip_plus4'] ?: null]);

            return array_filter([
                'name' => $name,
                'address_line1' => $check['primary_line'],
                'address_line2' => $check['secondary_line'] ?: null,
                'address_city' => $check['city'],
                'address_state' => $check['state'] ?: ($parcel->state ?: 'NJ'),
                'address_zip' => $check['zip'].($check['zip_plus4'] ? '-'.$check['zip_plus4'] : ''),
            ]);
        }

        return [
            'name' => $name,
            'address_line1' => $street,
            'address_city' => self::townName((string) $parcel->municipality),
            'address_state' => $parcel->state ?: 'NJ',
            'address_zip' => (string) $parcel->site_zip,
        ];
    }

    /** "PARSIPPANY-TROY HILLS TWP" -> "PARSIPPANY-TROY HILLS" (test mode only; live uses Lob's postal city). */
    public static function townName(string $municipality): string
    {
        return trim((string) preg_replace('/\s+(TWP|TOWNSHIP|BORO|BOROUGH|CITY|TOWN|VILLAGE)$/i', '', trim($municipality))) ?: 'NJ';
    }

    /** @param  array<string, mixed>  $values */
    private function finish(MailingRecipient $r, array $values): void
    {
        $r->update($values);
        self::finishIfDone($r->mailing_id);
    }

    /** When no home is pending any more, the mailing is sent. */
    public static function finishIfDone(string $mailingId): void
    {
        DB::transaction(function () use ($mailingId) {
            $mailing = Mailing::withoutGlobalScopes()->lockForUpdate()->find($mailingId);
            if ($mailing?->status === MailingStatus::Sending
                && ! MailingRecipient::where('mailing_id', $mailingId)->where('status', MailingRecipient::PENDING)->exists()) {
                $mailing->update(['status' => MailingStatus::Sent, 'completed_at' => now()]);
            }
        });
    }

    public function failed(\Throwable $e): void
    {
        $r = MailingRecipient::find($this->recipientId);
        if ($r?->status === MailingRecipient::PENDING) {
            $this->finish($r, ['status' => MailingRecipient::FAILED, 'error' => 'Could not send: '.class_basename($e)]);
        }
    }
}
