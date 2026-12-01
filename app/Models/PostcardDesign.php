<?php

namespace App\Models;

use App\Enums\PostcardSize;
use App\Models\Concerns\BelongsToTenant;
use App\Postcards\StarterDesign;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A brand's postcard artwork for one size: Lob template IDs or https PDF/PNG URLs. */
class PostcardDesign extends Model
{
    use BelongsToTenant, HasUlids;

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['active' => true, 'kind' => 'artwork'];

    protected function casts(): array
    {
        return ['size' => PostcardSize::class, 'active' => 'boolean', 'starter' => 'array'];
    }

    /** @return BelongsTo<Brand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function isStarter(): bool
    {
        return $this->kind === 'starter';
    }

    /** What Lob gets for one side: the built-in layout's HTML, or the template ID / URL. */
    public function artwork(string $side, bool $preview = false): string
    {
        if ($this->isStarter()) {
            $brand = Brand::withoutGlobalScopes()->findOrFail($this->brand_id);

            return StarterDesign::html($side, $this->size, (array) $this->starter, $brand, $preview);
        }

        return (string) ($side === 'front' ? $this->front : $this->back);
    }

    /** Lob merge variables for one home (the starter layout's {street}). */
    public function mergeVariables(?string $siteAddress): array
    {
        $uses = $this->isStarter() && str_contains(json_encode($this->starter) ?: '', '{street}');

        return $uses ? ['street' => StarterDesign::streetName($siteAddress)] : [];
    }

    /** A Lob template ID (tmpl_...) or an https URL to a PDF/PNG/JPG. */
    public static function validArtwork(string $value): bool
    {
        return (bool) preg_match('/^tmpl_[A-Za-z0-9]{8,64}$/', $value)
            || (str_starts_with($value, 'https://') && filter_var($value, FILTER_VALIDATE_URL) !== false);
    }
}
