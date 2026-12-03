<?php

namespace App\Mailing;

use App\Enums\MailingStatus;
use App\Enums\TargetAreaEvent;
use App\Jobs\SendMailing;
use App\Lob\LobClient;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\PostcardDesign;
use App\Models\TargetArea;
use App\Models\User;
use App\TargetAreas\Approval;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Turns an approved Target Area into a mailing ({AREA}-S{n}) and cancels one.
 *
 * Creating a mailing freezes its recipients: the homes eligible on the mail
 * date (do-not-mail list + 90-day cap, any brand). Writing them books those
 * homes at once, so a second mailing can't double-book them. On the mail date
 * the mailing is handed to Lob (SendMailing); the app holds it until then
 * because Lob's Developer plan can't schedule.
 */
final class MailingPlanner
{
    /** How far ahead a mailing can be scheduled. */
    public const MAX_DAYS_AHEAD = 60;

    public function __construct(private readonly Eligibility $eligibility, private readonly LobClient $lob) {}

    /**
     * What a mailing would cost, shown before Office confirms.
     *
     * @return array{homes: int, blocked: array{suppressed: int, recently_mailed: int, county_off: int}, price_per_card: float, postcards: float, verification_max: float, total_max: float}
     */
    public function estimate(TargetArea $area, PostcardDesign $design, CarbonImmutable $mailDate): array
    {
        $counts = Eligibility::counts($this->eligibility->forArea($area, $mailDate));
        $homes = $counts[Eligibility::ELIGIBLE];
        $price = $design->size->price();
        $postcards = round($homes * $price, 2);
        $verification = round($homes * (float) config('piu.lob.verification_price'), 2);

        return [
            'homes' => $homes,
            'blocked' => ['suppressed' => $counts[Eligibility::SUPPRESSED], 'recently_mailed' => $counts[Eligibility::RECENTLY_MAILED], 'county_off' => $counts[Eligibility::COUNTY_OFF]],
            'price_per_card' => $price,
            'postcards' => $postcards,
            'verification_max' => $verification,   // $0 while inside Lob's free 300 a month
            'total_max' => round($postcards + $verification, 2),
        ];
    }

    public function create(User $user, TargetArea $area, PostcardDesign $design, CarbonImmutable $mailDate): Mailing
    {
        Gate::forUser($user)->authorize('mail', $area);
        $today = CarbonImmutable::today(config('piu.timezone'));
        if ($mailDate->lt($today) || $mailDate->gt($today->addDays(self::MAX_DAYS_AHEAD))) {
            throw new InvalidArgumentException('Pick a mail date from today to '.self::MAX_DAYS_AHEAD.' days ahead.');
        }
        if ($design->brand_id !== $area->brand_id || ! $design->active) {
            throw new InvalidArgumentException('Pick an active design for '.($area->brand?->name ?? 'this brand').'.');
        }
        if (! $this->lob->configured()) {
            throw new InvalidArgumentException('Lob is not set up yet (LOB_API_KEY).');
        }

        $mailing = DB::transaction(function () use ($user, $area, $design, $mailDate) {
            // One mailing at a time per area: lock it, then number and book.
            DB::table('target_areas')->where('id', $area->id)->lockForUpdate()->first();

            $ids = $this->eligibility->forArea($area, $mailDate)
                ->filter(fn ($e) => $e['status'] === Eligibility::ELIGIBLE)->keys()->all();
            if ($ids === []) {
                throw new InvalidArgumentException('No homes in this area can be mailed on that date.');
            }

            $seq = (int) Mailing::withoutGlobalScopes()->where('target_area_id', $area->id)->max('sequence') + 1;
            $mailing = Mailing::withoutGlobalScopes()->create([
                'tenant_id' => $area->tenant_id,
                'brand_id' => $area->brand_id,
                'target_area_id' => $area->id,
                'postcard_design_id' => $design->id,
                'name' => "{$area->name}-S{$seq}",
                'sequence' => $seq,
                'status' => MailingStatus::Scheduled,
                'mail_date' => $mailDate->toDateString(),
                'size' => $design->size,
                'mail_type' => config('piu.lob.mail_type'),
                'test_mode' => $this->lob->testMode(),
                'estimated_cost' => round(count($ids) * $design->size->price(), 2),
                'created_by' => $user->id,
            ]);

            $now = now();
            foreach (array_chunk($ids, 500) as $chunk) {
                MailingRecipient::insert(array_map(fn (string $id) => [
                    'mailing_id' => $mailing->id, 'tenant_id' => $area->tenant_id, 'parcel_id' => $id,
                    'mail_date' => $mailDate->toDateString(), 'status' => MailingRecipient::PENDING,
                    'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
            }
            Approval::log($area, $user, TargetAreaEvent::MailingScheduled,
                "{$mailing->name}: ".count($ids)." homes, {$design->size->value}, mail date {$mailDate->format('M j, Y')}".($mailing->test_mode ? ' (TEST MODE)' : ''));

            return $mailing;
        });

        if ($mailDate->lte($today)) {
            SendMailing::dispatch($mailing->id);
        }

        return $mailing;
    }

    /** Cancel before it is handed to Lob. Its homes stop counting toward the cap. */
    public function cancel(User $user, Mailing $mailing): void
    {
        $area = TargetArea::withoutGlobalScopes()->findOrFail($mailing->target_area_id);
        Gate::forUser($user)->authorize('mail', $area);
        if ($mailing->status !== MailingStatus::Scheduled || $mailing->dispatched_at !== null) {
            throw new InvalidArgumentException('This mailing has already gone to Lob and can no longer be cancelled here.');
        }

        DB::transaction(function () use ($user, $mailing, $area) {
            $mailing->update(['status' => MailingStatus::Cancelled, 'cancelled_by' => $user->id, 'cancelled_at' => now()]);
            MailingRecipient::where('mailing_id', $mailing->id)->where('status', MailingRecipient::PENDING)
                ->update(['status' => MailingRecipient::CANCELLED, 'updated_at' => now()]);
            Approval::log($area, $user, TargetAreaEvent::MailingCancelled, $mailing->name);
        });
    }
}
