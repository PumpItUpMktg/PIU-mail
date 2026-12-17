<?php

namespace App\TargetAreas;

use App\Models\Parcel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds "cookie-cutter" homes near a seed and scores how alike they are (0-100).
 *
 * Style is only a booster: most NJ homes have no decoded style. Factors:
 *   year built 30 · lot size 20 · stories 15 · exterior 10 · assessed value 15
 *   (SAME municipality only: towns reassess in different years) · proximity 10.
 * A tolerance is the difference that scores half marks; twice it scores zero.
 * A factor with no data on either home is left out, but the denominator never
 * drops below MIN_EVIDENCE percent of the weights in use, so a home we know
 * nothing about cannot score high on proximity alone. Boosters: same style +5,
 * same dwelling type +3 (cap 100). A company's AreaRules can turn factors and
 * boosters off and change the weights; the defaults are the values above.
 */
final class LookalikeFinder
{
    public const WEIGHTS = [
        'year' => 30, 'lot' => 20, 'stories' => 15, 'exterior' => 10, 'value' => 15, 'proximity' => 10,
    ];

    /** Percent of the weights in use (60 of today's 100). */
    public const MIN_EVIDENCE = 60;

    public const STYLE_BONUS = 5;

    public const DWELLING_BONUS = 3;

    private const COLUMNS = 'p.id, p.municipality, p.yr_constr, p.calc_acre, p.stories, p.exterior_code,
        p.style_code, p.dwelling_type, p.net_value, p.owner_occupied';

    /** @return Collection<int, Lookalike> best first */
    public function find(Seed $seed, LookalikeCriteria $criteria): Collection
    {
        $s = DB::selectOne('SELECT '.self::COLUMNS.' FROM parcels p WHERE p.id = ?', [$seed->parcel->id]);

        $maxDwell = (int) config('piu.parcels.residential_max_dwell', 1);
        $point = 'ST_SetSRID(ST_MakePoint(?, ?), 4326)';
        $deg = $criteria->radiusM / 80000; // bbox prefilter (index); exact distance below

        $rows = DB::select(
            'SELECT '.self::COLUMNS.", ST_Distance(p.centroid::geography, {$point}::geography) AS dist
             FROM parcels p
             WHERE p.centroid && ST_Expand({$point}, ?)
               AND ST_DWithin(p.centroid::geography, {$point}::geography, ?)
               AND p.prop_class = '2' AND (p.dwell_units IS NULL OR p.dwell_units <= ?)
               AND p.id <> ?".($criteria->ownerOccupiedOnly ? ' AND p.owner_occupied IS TRUE' : ''),
            [$seed->lng, $seed->lat, $seed->lng, $seed->lat, $deg, $seed->lng, $seed->lat, $criteria->radiusM, $maxDwell, $seed->parcel->id],
        );

        return collect($rows)
            ->map(fn (object $c) => $this->score($s, $c, $criteria))
            ->filter(fn (Lookalike $l) => $l->score >= $criteria->minScore)
            ->sort(fn (Lookalike $a, Lookalike $b) => [$b->score, $a->distanceM] <=> [$a->score, $b->distanceM])
            ->take($criteria->maxHomes)
            ->values();
    }

    public function score(object $s, object $c, LookalikeCriteria $criteria): Lookalike
    {
        $parts = [];

        if ($s->yr_constr && $c->yr_constr) {
            $parts['year'] = self::falloff(abs($s->yr_constr - $c->yr_constr), $criteria->yearTolerance);
        }
        if ($s->calc_acre > 0 && $c->calc_acre > 0) {
            $parts['lot'] = self::falloff(self::relDiff((float) $s->calc_acre, (float) $c->calc_acre), $criteria->acreageTolerance);
        }
        if ($s->stories !== null && $c->stories !== null) {
            $d = abs((float) $s->stories - (float) $c->stories);
            $parts['stories'] = $d < 0.01 ? 1.0 : ($d <= 0.5 ? 0.5 : 0.0);
        }
        if ($s->exterior_code !== null && $c->exterior_code !== null) {
            $parts['exterior'] = $s->exterior_code === $c->exterior_code ? 1.0 : 0.0;
        }
        if ($s->net_value > 0 && $c->net_value > 0 && $s->municipality !== null && $s->municipality === $c->municipality) {
            $parts['value'] = self::falloff(self::relDiff((float) $s->net_value, (float) $c->net_value), $criteria->valueTolerance);
        }
        $dist = (float) $c->dist;
        $parts['proximity'] = max(0.0, 1 - $dist / max(1, $criteria->radiusM));

        $weights = $criteria->weights;
        $parts = array_filter($parts, fn (string $factor) => ($weights[$factor] ?? 0) > 0, ARRAY_FILTER_USE_KEY);
        $weight = 0;
        $earned = 0.0;
        foreach ($parts as $factor => $sim) {
            $weight += $weights[$factor];
            $earned += $weights[$factor] * $sim;
        }
        $floor = self::MIN_EVIDENCE / 100 * array_sum($weights);
        $score = $weight > 0 ? 100 * $earned / max($weight, $floor) : 0.0;

        if ($criteria->styleBonus && $s->style_code !== null && $s->style_code === $c->style_code) {
            $score += self::STYLE_BONUS;
        }
        if ($criteria->dwellingBonus && $s->dwelling_type !== null && $s->dwelling_type === $c->dwelling_type) {
            $score += self::DWELLING_BONUS;
        }

        return new Lookalike($c->id, round(min(100, $score), 2), (int) round($dist), $parts);
    }

    /** 1 at no difference, 0.5 at the tolerance, 0 at twice the tolerance. */
    private static function falloff(float $diff, float $tolerance): float
    {
        return max(0.0, 1 - $diff / (2 * $tolerance));
    }

    private static function relDiff(float $a, float $b): float
    {
        return abs($a - $b) / max($a, $b);
    }

    /** Convenience for callers holding a Parcel. */
    public function forParcel(Parcel $parcel, LookalikeCriteria $criteria): Collection
    {
        $seed = app(SeedResolver::class)->seed($parcel);

        return $seed ? $this->find($seed, $criteria) : collect();
    }
}
