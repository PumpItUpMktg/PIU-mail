<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company (e.g. Pump It Up Marketing). Global record: not itself scoped.
 */
class Tenant extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = ['name', 'slug', 'joby_api_key', 'joby_default_brand_id', 'joby_brand_map',
        'joby_synced_until', 'joby_last_sync_at', 'joby_last_error', 'tracerfy_api_key', 'zerobounce_api_key'];

    /** The Joby, Tracerfy and ZeroBounce keys are encrypted at rest and never serialized. */
    protected $hidden = ['joby_api_key', 'tracerfy_api_key', 'zerobounce_api_key'];

    /** A new company gets automatic Target Areas for jobs finished from now on (same rule as the migration). */
    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant): void {
            $tenant->auto_areas_since ??= now();
        });
    }

    protected function casts(): array
    {
        return [
            'joby_api_key' => 'encrypted',
            'auto_areas_since' => 'datetime',
            'tracerfy_api_key' => 'encrypted',
            'zerobounce_api_key' => 'encrypted',
            'joby_brand_map' => 'array',
            'joby_synced_until' => 'datetime',
            'joby_last_sync_at' => 'datetime',
        ];
    }

    /**
     * This company's Joby key. JOBY_API_KEY in the environment is a temporary
     * fallback for ONE company only (JOBY_FALLBACK_TENANT, default PIU), so a
     * shared key can never leak into another tenant.
     */
    public function jobyKey(): ?string
    {
        if (filled($this->joby_api_key)) {
            return $this->joby_api_key;
        }

        $fallback = (string) config('piu.joby.key');

        return $fallback !== '' && $this->slug === config('piu.joby.fallback_tenant') ? $fallback : null;
    }

    /** This company's Tracerfy key; TRACERFY_API_KEY only for TRACERFY_FALLBACK_TENANT (same rule as Joby). */
    public function tracerfyKey(): ?string
    {
        if (filled($this->tracerfy_api_key)) {
            return $this->tracerfy_api_key;
        }

        $fallback = (string) config('piu.tracerfy.key');

        return $fallback !== '' && $this->slug === config('piu.tracerfy.fallback_tenant') ? $fallback : null;
    }

    /** This company's ZeroBounce key; ZEROBOUNCE_API_KEY only for ZEROBOUNCE_FALLBACK_TENANT (same rule as Joby). */
    public function zerobounceKey(): ?string
    {
        if (filled($this->zerobounce_api_key)) {
            return $this->zerobounce_api_key;
        }

        $fallback = (string) config('piu.zerobounce.key');

        return $fallback !== '' && $this->slug === config('piu.zerobounce.fallback_tenant') ? $fallback : null;
    }

    /** @return HasMany<Brand, $this> */
    public function brands(): HasMany
    {
        return $this->hasMany(Brand::class);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
