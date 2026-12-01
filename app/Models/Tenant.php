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
        'joby_synced_until', 'joby_last_sync_at', 'joby_last_error'];

    /** The Joby key is encrypted at rest and never serialized. */
    protected $hidden = ['joby_api_key'];

    protected function casts(): array
    {
        return [
            'joby_api_key' => 'encrypted',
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
