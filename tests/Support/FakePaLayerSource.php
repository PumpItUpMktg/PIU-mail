<?php

namespace Tests\Support;

use App\Parcels\Source\PaLayerSource;
use App\Parcels\Source\SourcePage;

/**
 * Serves in-memory features per layer URL instead of the live county
 * servers. Like a careless server, it ignores outFields and returns every
 * attribute (owner fields included), so the tests prove we drop them.
 */
class FakePaLayerSource implements PaLayerSource
{
    /** @var array<string, list<array<string, mixed>>> layer url => features (GeoJSON) */
    public array $layers = [];

    /** @var array<string, list<array<string, mixed>>> layer url => attribute rows */
    public array $tables = [];

    /** @var list<array{url: string, fields: list<string>, where: string}> */
    public array $requests = [];

    public function layerInfo(string $url): array
    {
        return ['name' => 'Fake', 'maxRecordCount' => 1000, 'objectIdField' => 'OBJECTID',
            'editingInfo' => ['dataLastEditDate' => 1764460800000]];
    }

    public function count(string $url, string $where = '1=1'): int
    {
        return count($this->layers[$url] ?? []);
    }

    public function page(string $url, array $fields, string $where, int $offset, int $limit, string $geometry = 'full'): SourcePage
    {
        $this->requests[] = ['url' => $url, 'fields' => $fields, 'where' => $where];
        $all = $this->layers[$url] ?? [];

        return new SourcePage(array_slice($all, $offset, $limit), $offset + $limit < count($all));
    }

    public function rows(string $url, array $fields, string $where): array
    {
        $this->requests[] = ['url' => $url, 'fields' => $fields, 'where' => $where];
        preg_match_all("/'((?:[^']|'')*)'/", $where, $m);
        $keys = array_map(fn ($k) => str_replace("''", "'", $k), $m[1]);
        preg_match('/^(\w+) IN/', $where, $f);

        return array_values(array_filter($this->tables[$url] ?? [], fn ($r) => in_array((string) ($r[$f[1]] ?? ''), $keys, true)));
    }
}
