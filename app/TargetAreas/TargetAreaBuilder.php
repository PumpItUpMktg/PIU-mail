<?php

namespace App\TargetAreas;

use App\Enums\SeedType;
use App\Enums\TargetAreaEvent;
use App\Enums\TargetAreaStatus;
use App\Models\Brand;
use App\Models\Parcel;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\User;
use App\Support\CurrentTenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Creates a draft Target Area: name, seed, criteria and the suggested
 * lookalike homes, in one transaction. The tenant is the brand's tenant; a
 * user can only use a brand of their own tenant (super admins: any).
 */
final class TargetAreaBuilder
{
    private const NAME_ATTEMPTS = 5;

    public function __construct(
        private readonly NameGenerator $names,
        private readonly LookalikeFinder $finder,
    ) {}

    /** @param  array<string, mixed>  $criteria  overrides of the company's AreaRules (piu.lookalike keys) */
    public function create(
        User $user,
        Brand $brand,
        Seed $seed,
        ?string $subdivision = null,
        array $criteria = [],
        ?string $notes = null,
        SeedType $seedType = SeedType::FieldFind,
        ?string $jobyJobId = null,
    ): TargetArea {
        if (! $user->isSuperAdmin() && $user->tenant_id !== $brand->tenant_id) {
            throw new InvalidArgumentException('That brand belongs to another company.');
        }

        $rules = AreaRules::forTenant($brand->tenant_id);
        $lookalike = $rules->criteria($criteria);
        $members = $this->finder->find($seed, $lookalike);
        $subdivision = self::clean($subdivision);

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($user, $brand, $seed, $subdivision, $lookalike, $members, $notes, $seedType, $jobyJobId, $rules) {
                    $name = $this->names->next($brand->tenant_id, $subdivision, $seed->address(), $seed->county());

                    $area = app(CurrentTenant::class)->withoutScope(fn () => TargetArea::create($name + [
                        'tenant_id' => $brand->tenant_id,
                        'brand_id' => $brand->id,
                        'created_by' => $user->id,
                        'subdivision' => $subdivision,
                        'status' => TargetAreaStatus::Draft,
                        'seed_type' => $seedType,
                        'seed_address' => $seed->address(),
                        'seed_parcel_id' => $seed->parcel->id,
                        'joby_job_id' => $jobyJobId,
                        'seed_point' => DB::raw(sprintf('ST_SetSRID(ST_MakePoint(%.8F, %.8F), 4326)', $seed->lng, $seed->lat)),
                        'criteria' => $lookalike->toArray(),
                        'frequency_cap_days' => $rules->frequencyCapDays(),
                        'notes' => $notes,
                    ]));

                    $now = now();
                    foreach ($members->chunk(500) as $chunk) {
                        TargetAreaParcel::insert($chunk->map(fn (Lookalike $l) => [
                            'target_area_id' => $area->id,
                            'parcel_id' => $l->parcelId,
                            'score' => $l->score,
                            'distance_m' => $l->distanceM,
                            'source' => TargetAreaParcel::SOURCE_SUGGESTED,
                            'included' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ])->all());
                    }

                    Approval::log($area, $user, TargetAreaEvent::Created);

                    return $area->refresh();
                });
            } catch (QueryException $e) {
                // Two areas named at the same moment: take the next SEQ.
                if (! self::isNameClash($e) || $attempt >= self::NAME_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Change the subdivision (Office). The name follows: same county and
     * month, next free SEQ for the new subdivision.
     */
    public function rename(TargetArea $area, ?string $subdivision, ?User $by = null): TargetArea
    {
        $subdivision = self::clean($subdivision);
        $key = NameGenerator::subdivisionKey($subdivision, $area->seed_address);

        if ($key === $area->name_key) {
            $area->update(['subdivision' => $subdivision]);

            return $area;
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($area, $subdivision, $key, $by) {
                    $max = TargetArea::withoutGlobalScopes()->where('tenant_id', $area->tenant_id)
                        ->where('name_key', $key)->where('county', $area->county)->where('yymm', $area->yymm)->max('seq');
                    $seq = ((int) $max) + 1;

                    $old = $area->name;
                    $area->update([
                        'subdivision' => $subdivision,
                        'name_key' => $key,
                        'seq' => $seq,
                        'name' => NameGenerator::format($key, $area->county, $area->yymm, $seq),
                    ]);
                    Approval::log($area, $by, TargetAreaEvent::Renamed, "{$old} → {$area->name}");

                    return $area;
                });
            } catch (QueryException $e) {
                if (! self::isNameClash($e) || $attempt >= self::NAME_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /** Add a home by hand (not suggested), or re-include one that was excluded. */
    public function addParcel(TargetArea $area, Parcel $parcel): TargetAreaParcel
    {
        $member = TargetAreaParcel::firstOrNew(
            ['target_area_id' => $area->id, 'parcel_id' => $parcel->id],
            ['source' => TargetAreaParcel::SOURCE_MANUAL],
        );
        $member->included = true;
        $member->save();

        return $member;
    }

    public function setIncluded(TargetArea $area, string $parcelId, bool $included): void
    {
        TargetAreaParcel::where('target_area_id', $area->id)->where('parcel_id', $parcelId)->update(['included' => $included]);
    }

    private static function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function isNameClash(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? null) === '23505' && str_contains($e->getMessage(), 'target_areas_tenant_id_name_unique');
    }
}
