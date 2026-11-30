<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Suppression;
use App\Models\User;

/** Anyone in the company can add (a tech hears "don't mail me"); only Office removes. */
class SuppressionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin() || $user->tenant_id !== null;
    }

    public function create(User $user): bool
    {
        return $user->tenant_id !== null || $user->isSuperAdmin();
    }

    public function delete(User $user, Suppression $s): bool
    {
        return $user->role !== Role::Tech && ($user->isSuperAdmin() || $user->tenant_id === $s->tenant_id);
    }
}
