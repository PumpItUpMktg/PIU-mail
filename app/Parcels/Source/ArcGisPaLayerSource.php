<?php

namespace App\Parcels\Source;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;

/**
 * ArcGIS REST reader for the Pennsylvania county layers. Queries are POSTed
 * (a join's "PIN IN (...)" list is too long for a URL).
 */
class ArcGisPaLayerSource implements PaLayerSource
{
    use ArcGisHttp;

    /** ~5 m at PA's latitude. */
    public const SIMPLIFY_DEGREES = 0.00005;

    public function __construct(
        private readonly int $timeout = 120,
        private readonly int $maxResponseBytes = 16 * 1024 * 1024,
    ) {}

    protected function sourceLabel(): string
    {
        return 'PA parcel source';
    }

    public function layerInfo(string $url): array
    {
        return Cache::remember('piu:pa-layer-info:'.md5($url), 3600, fn () => $this->get($url, ['f' => 'json'], 'layer info'));
    }

    public function count(string $url, string $where = '1=1'): int
    {
        return (int) ($this->post($url.'/query', ['where' => $where, 'returnCountOnly' => 'true', 'f' => 'json'], 'count')['count'] ?? 0);
    }

    public function page(string $url, array $fields, string $where, int $offset, int $limit, string $geometry = 'full'): SourcePage
    {
        $query = [
            'where' => $where,
            'outFields' => implode(',', $fields),
            'outSR' => 4326,
            'returnGeometry' => $geometry === 'none' ? 'false' : 'true',
            'geometryPrecision' => 6,
            'orderByFields' => $this->objectIdField($url).' ASC',
            'resultOffset' => $offset,
            'resultRecordCount' => $limit,
            'f' => 'geojson',
        ];
        if ($geometry === 'simplified') {
            $query['maxAllowableOffset'] = self::SIMPLIFY_DEGREES;
        }

        $json = $this->post($url.'/query', $query, 'page');

        return new SourcePage(
            array_values($json['features'] ?? []),
            (bool) ($json['exceededTransferLimit'] ?? $json['properties']['exceededTransferLimit'] ?? false),
        );
    }

    public function rows(string $url, array $fields, string $where): array
    {
        $rows = [];
        $offset = 0;
        $size = (int) ($this->layerInfo($url)['maxRecordCount'] ?? 1000) ?: 1000;

        do {
            $json = $this->post($url.'/query', [
                'where' => $where,
                'outFields' => implode(',', $fields),
                'returnGeometry' => 'false',
                'orderByFields' => $this->objectIdField($url).' ASC',
                'resultOffset' => $offset,
                'resultRecordCount' => $size,
                'f' => 'json',
            ], 'join');
            $batch = array_map(fn ($f) => (array) ($f['attributes'] ?? []), $json['features'] ?? []);
            array_push($rows, ...$batch);
            $offset += count($batch);
        } while ($batch !== [] && (($json['exceededTransferLimit'] ?? false) || count($batch) >= $size));

        return $rows;
    }

    private function objectIdField(string $url): string
    {
        $info = $this->layerInfo($url);
        if (! empty($info['objectIdField'])) {
            return (string) $info['objectIdField'];
        }
        foreach ($info['fields'] ?? [] as $f) {
            if (($f['type'] ?? null) === 'esriFieldTypeOID') {
                return (string) $f['name'];
            }
        }

        return 'OBJECTID';
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    private function post(string $url, array $form, string $operation): array
    {
        try {
            $response = $this->http()->asForm()->post($url, $form);
        } catch (ConnectionException $e) {
            throw new SourceRequestException("{$this->sourceLabel()} {$operation}: connection failed ({$e->getMessage()})");
        }

        return $this->decode($response, $operation);
    }
}
