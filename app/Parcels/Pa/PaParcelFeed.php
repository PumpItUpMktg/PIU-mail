<?php

namespace App\Parcels\Pa;

use App\Parcels\MappedParcel;
use App\Parcels\ParcelImporter;
use App\Parcels\ParcelUpserter;
use App\Parcels\Source\PaLayerSource;
use App\Parcels\Source\SourcePage;
use InvalidArgumentException;

/**
 * The Pennsylvania side of the parcel importer: pages one county's parcel
 * layer, joins its assessment table (when it has one) and maps each feature
 * through the county's definition. Same paging contract as the NJ source, so
 * ParcelImporter's split / degraded-outline handling applies unchanged.
 */
final class PaParcelFeed
{
    /** Keys per join request (POSTed, so length is not the limit). */
    private const JOIN_CHUNK = 200;

    public function __construct(private readonly PaLayerSource $source) {}

    public function handles(string $county): bool
    {
        return PaCounties::find($county) !== null;
    }

    public function layerVersion(string $county): ?string
    {
        $info = $this->source->layerInfo($this->county($county)->layerUrl());
        $ms = $info['editingInfo']['dataLastEditDate'] ?? $info['editingInfo']['lastEditDate'] ?? null;

        return $ms ? gmdate('Y-m-d\TH:i:s\Z', intdiv((int) $ms, 1000)) : null;
    }

    public function count(string $county): int
    {
        $def = $this->county($county);

        return $this->source->count($def->layerUrl(), $def->where());
    }

    /**
     * One page of parcel features, each carrying its joined assessment row
     * under JOINED (in memory only).
     */
    public function page(string $county, int $offset, int $limit, string $geometry = 'full'): SourcePage
    {
        $def = $this->county($county);
        $page = $this->source->page($def->layerUrl(), $def->fields(), $def->where(), $offset, $limit, $geometry);

        $join = $def->join();
        if ($join === null || $page->features === []) {
            return $page;
        }

        $keys = [];
        foreach ($page->features as $f) {
            $k = self::key(($f['properties'] ?? [])[$join->localKey] ?? null);
            if ($k !== null) {
                $keys[$k] = true;
            }
        }

        $rows = [];
        foreach (array_chunk(array_keys($keys), self::JOIN_CHUNK) as $chunk) {
            $in = implode(',', array_map(fn ($k) => "'".str_replace("'", "''", (string) $k)."'", $chunk));
            $where = "{$join->remoteKey} IN ({$in})".($join->where !== '1=1' ? " AND ({$join->where})" : '');
            foreach ($this->source->rows($join->url, $join->fields, $where) as $row) {
                $k = self::key($row[$join->remoteKey] ?? null);
                if ($k !== null) {
                    $rows[$k] ??= $row; // first row wins (e.g. card 1)
                }
            }
        }

        $features = array_map(function (array $f) use ($join, $rows) {
            $k = self::key(($f['properties'] ?? [])[$join->localKey] ?? null);
            $f[self::JOINED] = $k !== null ? ($rows[$k] ?? []) : [];

            return $f;
        }, $page->features);

        return new SourcePage($features, $page->exceededTransferLimit);
    }

    public const JOINED = 'piu_joined';

    /** @param  array<string, mixed>  $feature */
    public function map(string $county, array $feature): MappedParcel
    {
        $def = $this->county($county);
        $a = self::allowed((array) ($feature['properties'] ?? []), $def->fields());
        $j = ($join = $def->join()) ? self::allowed((array) ($feature[self::JOINED] ?? []), $join->fields) : [];

        $id = self::key($a[$def->idField()] ?? null);
        $mapped = $def->columns($a, $j);
        $columns = array_merge(
            array_fill_keys(ParcelUpserter::COLUMNS, null),
            ['sale_nominal' => false],
            array_intersect_key($mapped, array_flip(ParcelUpserter::COLUMNS)),
            [
                'pcl_guid' => $id !== null ? "PA:{$def->fips()}:{$id}" : null,
                'pams_pin' => $id,
                'county' => $def->key(),
                'state' => 'PA',
                // Owner fields are never read in PA; a homestead flag may say it.
                'owner_occupied' => $mapped['owner_occupied'] ?? null,
                'geometry_note' => $feature[ParcelImporter::GEOMETRY_NOTE] ?? null,
            ],
        );
        $columns['sale_nominal'] = (bool) ($columns['sale_nominal'] ?? false) || ($columns['sale_price'] ?? null) === 1;

        return new MappedParcel(
            columns: $columns,
            sourceAttributes: $j === [] ? $a : $a + ['assessment' => $j],
            geometryJson: self::polygon($feature['geometry'] ?? null),
            bldgDescPresent: false,
            bldgDescDecoded: false,
        );
    }

    private function county(string $county): PaCounty
    {
        return PaCounties::find($county) ?? throw new InvalidArgumentException("No Pennsylvania source for {$county}");
    }

    /**
     * Belt and braces: keep only allowlisted fields (case-insensitive), so a
     * server that ignores outFields still can't hand us owner data.
     *
     * @param  array<string, mixed>  $attrs
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private static function allowed(array $attrs, array $fields): array
    {
        $want = [];
        foreach ($fields as $f) {
            $want[strtoupper($f)] = $f;
        }
        $out = [];
        foreach ($attrs as $k => $v) {
            $name = $want[strtoupper((string) $k)] ?? null;
            if ($name !== null && ! preg_match(PaCounty::OWNER_FIELD_PATTERN, $name)) {
                $out[$name] = is_string($v) ? trim($v) : $v;
            }
        }

        return $out;
    }

    private static function key(mixed $v): ?string
    {
        if (! is_scalar($v)) {
            return null;
        }
        $k = trim((string) $v);

        return $k === '' ? null : $k;
    }

    private static function polygon(mixed $geometry): ?string
    {
        if (! is_array($geometry) || ! in_array($geometry['type'] ?? null, ['Polygon', 'MultiPolygon'], true) || empty($geometry['coordinates'])) {
            return null;
        }

        return json_encode(['type' => $geometry['type'], 'coordinates' => $geometry['coordinates']]) ?: null;
    }
}
