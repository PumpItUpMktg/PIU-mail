<?php

namespace App\Models;

use App\Enums\SuppressionReason;
use App\Models\Concerns\BelongsToTenant;
use App\Parcels\StreetNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A home this company must never mail (every brand, or one brand). */
class Suppression extends Model
{
    use BelongsToTenant, HasUlids, SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['reason' => SuppressionReason::class, 'expires_on' => 'date'];
    }

    /** @param  Builder<Suppression>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', now()->toDateString()));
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

    /** Street + ZIP comparison key ("12 N MAIN ST|07054"). */
    public static function keyFor(?string $street, ?string $zip): ?string
    {
        $street = StreetNormalizer::key($street);
        $zip = substr(preg_replace('/\D/', '', (string) $zip), 0, 5);

        return $street === null || strlen($zip) !== 5 ? null : $street.'|'.$zip;
    }
}
