<?php

namespace App\Parcels\Source;

/**
 * Reads one Pennsylvania county's ArcGIS layer (parcels, or an assessment
 * table joined to them). Callers always name the fields they want: owner
 * fields are never requested, so they never even reach our memory.
 */
interface PaLayerSource
{
    /** @return array<string, mixed> layer metadata (fields, maxRecordCount, objectIdField, editingInfo) */
    public function layerInfo(string $url): array;

    public function count(string $url, string $where = '1=1'): int;

    /**
     * GeoJSON features (WGS84), ordered by object id.
     *
     * @param  list<string>  $fields
     * @param  string  $geometry  'full', 'simplified' (~5 m) or 'none'
     */
    public function page(string $url, array $fields, string $where, int $offset, int $limit, string $geometry = 'full'): SourcePage;

    /**
     * Attribute rows matching $where (no geometry), all pages.
     *
     * @param  list<string>  $fields
     * @return list<array<string, mixed>>
     */
    public function rows(string $url, array $fields, string $where): array;
}
