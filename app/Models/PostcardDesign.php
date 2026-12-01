<?php

namespace App\Models;

use App\Enums\PostcardSize;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A brand's postcard artwork for one size: Lob template IDs or https PDF/PNG URLs. */
class PostcardDesign extends Model
{
    use BelongsToTenant, HasUlids;

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['size' => PostcardSize::class, 'active' => 'boolean'];
    }

    /** @return BelongsTo<Brand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /** A Lob template ID (tmpl_...) or an https URL to a PDF/PNG/JPG. */
    public static function validArtwork(string $value): bool
    {
        return (bool) preg_match('/^tmpl_[A-Za-z0-9]{8,64}$/', $value)
            || (str_starts_with($value, 'https://') && filter_var($value, FILTER_VALIDATE_URL) !== false);
    }
}
