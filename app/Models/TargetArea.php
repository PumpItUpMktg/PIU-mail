<?php

namespace App\Models;

use App\Enums\SeedType;
use App\Enums\TargetAreaStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A named group of lookalike homes around a seed address. Tenant-owned and
 * tied to one brand. seed_point is written with raw SQL (PostGIS).
 */
class TargetArea extends Model
{
    use BelongsToTenant, HasFactory, HasUlids, SoftDeletes;

    protected $guarded = ['id'];

    protected $hidden = ['seed_point'];

    protected function casts(): array
    {
        return [
            'status' => TargetAreaStatus::class,
            'seed_type' => SeedType::class,
            'criteria' => 'array',
            'seq' => 'integer',
            'frequency_cap_days' => 'integer',
        ];
    }

    /** @return BelongsTo<Brand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<Parcel, $this> */
    public function seedParcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class, 'seed_parcel_id');
    }

    /** @return HasMany<TargetAreaParcel, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(TargetAreaParcel::class);
    }

    public function frequencyCapDays(): int
    {
        return $this->frequency_cap_days ?? (int) config('piu.frequency_cap.default_days', 90);
    }

    public function isEditable(): bool
    {
        return $this->status === TargetAreaStatus::Draft;
    }
}
