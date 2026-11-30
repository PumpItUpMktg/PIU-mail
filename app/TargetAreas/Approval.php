<?php

namespace App\TargetAreas;

use App\Enums\TargetAreaEvent;
use App\Enums\TargetAreaStatus;
use App\Models\TargetArea;
use App\Models\TargetAreaLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Draft -> (submit) -> Pending -> (approve) -> Approved -> (archive) -> Archived
 *                         \-> (send back, with a reason) -> Draft
 * Office may approve a draft directly. Every change is logged.
 */
final class Approval
{
    public function submit(User $user, TargetArea $area): void
    {
        Gate::forUser($user)->authorize('submit', $area);
        $this->requireHomes($area);
        $this->move($user, $area, TargetAreaStatus::PendingApproval, TargetAreaEvent::Submitted, null, ['submitted_at' => now()]);
    }

    public function approve(User $user, TargetArea $area, ?string $note = null): void
    {
        Gate::forUser($user)->authorize('approve', $area);
        $this->requireHomes($area);
        $this->move($user, $area, TargetAreaStatus::Approved, TargetAreaEvent::Approved, $note, ['approved_by' => $user->id, 'approved_at' => now()]);
    }

    public function sendBack(User $user, TargetArea $area, string $reason): void
    {
        Gate::forUser($user)->authorize('sendBack', $area);
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Say what needs to change.');
        }
        $this->move($user, $area, TargetAreaStatus::Draft, TargetAreaEvent::SentBack, trim($reason), ['submitted_at' => null]);
    }

    public function archive(User $user, TargetArea $area): void
    {
        Gate::forUser($user)->authorize('archive', $area);
        $this->move($user, $area, TargetAreaStatus::Archived, TargetAreaEvent::Archived, null);
    }

    public static function log(TargetArea $area, ?User $user, TargetAreaEvent $event, ?string $note = null): void
    {
        TargetAreaLog::create(['target_area_id' => $area->id, 'user_id' => $user?->id, 'event' => $event, 'note' => $note]);
    }

    /** @param  array<string, mixed>  $extra */
    private function move(User $user, TargetArea $area, TargetAreaStatus $to, TargetAreaEvent $event, ?string $note, array $extra = []): void
    {
        DB::transaction(function () use ($user, $area, $to, $event, $note, $extra) {
            $area->update(['status' => $to] + $extra);
            self::log($area, $user, $event, $note);
        });
    }

    private function requireHomes(TargetArea $area): void
    {
        if (! $area->members()->where('included', true)->exists()) {
            throw new InvalidArgumentException('This Target Area has no homes.');
        }
    }
}
