<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A brand under a tenant (e.g. Sump Pump Gurus). Tenant-scoped. Archived
 * brands keep their history but leave every picker.
 */
class Brand extends Model
{
    use BelongsToTenant, HasFactory, HasUlids;

    protected $fillable = [
        'tenant_id', 'name', 'slug', 'logo_path', 'primary_color',
        'phone', 'website_url', 'return_address', 'archived_at',
    ];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    /**
     * Brands that appear in pickers (not archived).
     *
     * @param  Builder<Brand>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /**
     * Whether the app shows brands at all: only when a company in view has
     * more than one active brand (owner decision 2026-12-02). Tenant-scoped,
     * so a super admin sees brands only when some company has several.
     */
    public static function showInApp(): bool
    {
        return static::query()->active()->selectRaw('tenant_id')->groupBy('tenant_id')->havingRaw('count(*) > 1')->exists();
    }
}
