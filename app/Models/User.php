<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Users belong to a tenant, except super admins (tenant_id null).
 * Users see every brand in their tenant.
 */
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUlids, Notifiable;

    protected $fillable = ['tenant_id', 'role', 'name', 'email', 'password', 'joby_field_worker_id', 'deactivated_at'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'deactivated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === Role::SuperAdmin;
    }

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    /** Office (not tech, not super admin: they use /admin > Users) manages the company's tech logins. */
    public function canManageTeam(): bool
    {
        return $this->role === Role::Office && $this->tenant_id !== null && $this->isActive();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // Relay 01 ships only super-admin screens. Office/Tech screens arrive
        // with Target Areas (relay 02+).
        return $this->isSuperAdmin() && $this->isActive();
    }
}
