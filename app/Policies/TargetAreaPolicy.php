<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\TargetArea;
use App\Models\User;

/**
 * Tech: creates Target Areas and edits their own drafts (notes, homes).
 * Office: everything a tech can, plus edit the subdivision, approve, delete.
 * Super admin: everything, every tenant. Approval itself ships in relay 03.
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

    public function update(User $user, TargetArea $area): bool
    {
        if (! $this->sameCompany($user, $area) || ! $area->isEditable()) {
            return false;
        }

        return $user->role !== Role::Tech || $area->created_by === $user->id;
    }

    public function editSubdivision(User $user, TargetArea $area): bool
    {
        return $this->sameCompany($user, $area) && $user->role !== Role::Tech;
    }

    public function approve(User $user, TargetArea $area): bool
    {
        return $this->sameCompany($user, $area) && $user->role->canApproveTargetAreas();
    }

    public function delete(User $user, TargetArea $area): bool
    {
        return $this->sameCompany($user, $area) && $user->role !== Role::Tech && $area->isEditable();
    }

    private function sameCompany(User $user, TargetArea $area): bool
    {
        return $user->isSuperAdmin() || ($user->tenant_id !== null && $user->tenant_id === $area->tenant_id);
    }
}
