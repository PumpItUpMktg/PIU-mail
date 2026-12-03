<?php

namespace App\Parcels\Source;

use Illuminate\Support\Facades\Cache;

/**
 * Pages the NJOGIS parcel composite over ArcGIS REST (no GDAL needed).
 */
class ArcGisNjParcelSource implements NjParcelSource
{
    use ArcGisHttp;

    /** ~5 m at NJ's latitude. */
    public const SIMPLIFY_DEGREES = 0.00005;

    public function __construct(
        private readonly string $layerUrl,
        private readonly int $timeout = 120,
        private readonly string $countyField = 'COUNTY',
        private readonly int $maxResponseBytes = 16 * 1024 * 1024,
    ) {}

    protected function sourceLabel(): string
    {
        return 'NJ parcel source';
    }

    public function layerInfo(): array
    {
        return Cache::remember('piu:nj-parcels:layer-info:'.md5($this->layerUrl), 3600, function () {
            return $this->get($this->layerUrl, ['f' => 'json'], 'layer info');
        });
    }

    public function layerVersion(): ?string
    {
        $info = $this->layerInfo();
        $ms = $info['editingInfo']['dataLastEditDate'] ?? $info['editingInfo']['lastEditDate'] ?? null;

        return $ms ? gmdate('Y-m-d\TH:i:s\Z', intdiv((int) $ms, 1000)) : null;
    }

    public function count(string $county, ?string $extraWhere = null): int
    {
        $where = $this->countyWhere($county).($extraWhere ? " AND ({$extraWhere})" : '');
        $json = $this->get($this->layerUrl.'/query', ['where' => $where, 'returnCountOnly' => 'true', 'f' => 'json'], 'count');

        return (int) ($json['count'] ?? 0);
    }

    public function page(string $county, int $offset, int $limit, string $geometry = 'full'): SourcePage
    {
        $query = [
            'where' => $this->countyWhere($county),
            'outFields' => '*',
            'outSR' => 4326,
            'returnGeometry' => $geometry === 'none' ? 'false' : 'true',
            // 6 decimal places of a degree is ~10 cm, finer than the source's
            // own accuracy; roughly halves the payload (Ocean pages hit 132 MB).
            'geometryPrecision' => 6,
            'orderByFields' => $this->objectIdField().' ASC',
            'resultOffset' => $offset,
            'resultRecordCount' => $limit,
            'f' => 'geojson',
        ];

        if ($geometry === 'simplified') {
            // Server-side generalization, in output units (degrees): ~5 m.
            $query['maxAllowableOffset'] = self::SIMPLIFY_DEGREES;
        }

        $json = $this->get($this->layerUrl.'/query', $query, 'page');

        $features = array_values($json['features'] ?? []);
        $exceeded = (bool) ($json['exceededTransferLimit'] ?? $json['properties']['exceededTransferLimit'] ?? false);

        return new SourcePage($features, $exceeded);
    }

    public function dateRangesByCounty(): array
    {
        $stats = [];
        foreach (['PCL_PBDATE' => ['pub_min', 'pub_max'], 'PCLLASTUPD' => ['upd_min', 'upd_max']] as $field => [$min, $max]) {
            $stats[] = ['statisticType' => 'min', 'onStatisticField' => $field, 'outStatisticFieldName' => $min];
            $stats[] = ['statisticType' => 'max', 'onStatisticField' => $field, 'outStatisticFieldName' => $max];
        }
        $stats[] = ['statisticType' => 'count', 'onStatisticField' => $this->objectIdField(), 'outStatisticFieldName' => 'n'];

        $json = $this->get($this->layerUrl.'/query', [
            'where' => '1=1',
            'groupByFieldsForStatistics' => $this->countyField,
            'outStatistics' => json_encode($stats),
            'f' => 'json',
        ], 'date ranges');

        $out = [];
        foreach ($json['features'] ?? [] as $f) {
            $a = array_change_key_case($f['attributes'] ?? [], CASE_LOWER);
            $county = strtoupper(trim((string) ($a[strtolower($this->countyField)] ?? '')));
            $out[$county] = [
                'pub_min' => $a['pub_min'] ?? null,
                'pub_max' => $a['pub_max'] ?? null,
                'upd_min' => $a['upd_min'] ?? null,
                'upd_max' => $a['upd_max'] ?? null,
                'count' => (int) ($a['n'] ?? 0),
            ];
        }
        ksort($out);

        return $out;
    }

    private function objectIdField(): string
    {
        return (string) ($this->layerInfo()['objectIdField'] ?? 'OBJECTID');
    }

    private function countyWhere(string $county): string
    {
        $value = str_replace("'", "''", strtoupper($county));

        return "UPPER({$this->countyField}) = '{$value}'";
    }

}
