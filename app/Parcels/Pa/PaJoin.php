<?php

namespace App\Parcels\Pa;

/**
 * A second county layer (usually the assessment/CAMA table) joined to each
 * page of parcels: remoteKey on that layer = localKey on the parcel layer.
 * fields is an allowlist of non-owner fields, like PaCounty::fields().
 */
final readonly class PaJoin
{
    /**
     * @param  list<string>  $fields
     */
    public function __construct(
        public string $url,
        public string $localKey,
        public string $remoteKey,
        public array $fields,
        public string $where = '1=1',
    ) {}
}
