<?php

namespace App\Policies;

use App\Enums\Role;
use App\Enums\TargetAreaStatus;
use App\Models\TargetArea;
use App\Models\User;

/**
 * Tech: creates Target Areas, edits and submits their own drafts.
 * Office: also edits any draft or pending area, renames (subdivision),
 * approves, sends back, archives and deletes drafts.
 * Super admin: everything, every company. Approved areas are frozen.
 */
class TargetAreaPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin() || $user->tenant_id !== null;
    }

    public function view(User $user, TargetArea $area): bool
    {
        return $this->sameCompany($user, $area);
    }

    public function create(User $user): bool
    {
        return ($user->isSuperAdmin() || $user->tenant_id !== null) && $user->role->canCreateTargetAreas();
    }

    /** Homes and notes. Drafts: the creator or Office. Pending: Office only. */
    public function update(User $user, TargetArea $area): bool
    {
        if (! $this->sameCompany($user, $area)) {
            return false;
        }

        return match ($area->status) {
            TargetAreaStatus::Draft => $this->isOffice($user) || $area->created_by === $user->id,
            TargetAreaStatus::PendingApproval => $this->isOffice($user),
            default => false,
        };
    }

    public function editSubdivision(User $user, TargetArea $area): bool
    {
        return $this->sameCompany($user, $area) && $this->isOffice($user)
            && in_array($area->status, [TargetAreaStatus::Draft, TargetAreaStatus::PendingApproval], true);
    }

    public function submit(User $user, TargetArea $area): bool
    {
        return $area->status === TargetAreaStatus::Draft && $this->update($user, $area);
    }

    public function approve(User $user, TargetArea $area): bool
    {
        return $this->sameCompany($user, $area) && $user->role->canApproveTargetAreas()
            && in_array($area->status, [TargetAreaStatus::Draft, TargetAreaStatus::PendingApproval], true);
    }

    public function sendBack(User $user, TargetArea $area): bool
    {
        return $this->sameCompany($user, $area) && $user->role->canApproveTargetAreas()
            && $area->status === TargetAreaStatus::PendingApproval;
    }

    public function archive(User $user, TargetArea $area): bool
    {
        return $this->sameCompany($user, $area) && $this->isOffice($user) && $area->status === TargetAreaStatus::Approved;
    }

    /** Create or cancel a mailing: Office / super admin, approved areas only. */
    public function mail(User $user, TargetArea $area): bool
    {
        return $this->sameCompany($user, $area) && $user->role->canSendMailings() && $area->status === TargetAreaStatus::Approved;
    }

    /**
     * Trace owners, check emails and review owner names: as for mailing, and
     * also on an automatic area waiting for approval, so Office can review the
     * names before approving it (owner decision 2026-12-12).
     */
    public function owners(User $user, TargetArea $area): bool
    {
        return $this->mail($user, $area) || ($this->sameCompany($user, $area) && $user->role->canSendMailings()
            && $area->auto_steps !== null && $area->status === TargetAreaStatus::PendingApproval);
    }

    public function delete(User $user, TargetArea $area): bool
    {
        return $this->sameCompany($user, $area) && $this->isOffice($user) && $area->status === TargetAreaStatus::Draft;
    }

    private function isOffice(User $user): bool
    {
        return $user->role !== Role::Tech;
    }

    private function sameCompany(User $user, TargetArea $area): bool
    {
        return $user->isSuperAdmin() || ($user->tenant_id !== null && $user->tenant_id === $area->tenant_id);
    }
}
