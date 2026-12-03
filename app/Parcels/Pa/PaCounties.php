<?php

namespace App\Parcels\Pa;

/**
 * Registry of the Pennsylvania county definitions (see PaCountyList for the
 * matching counties rows, and docs/pa-parcels.md for sources and licences).
 */
final class PaCounties
{
    /** @var list<class-string<PaCounty>> */
    public const DEFINITIONS = [
        Counties\Berks::class,
        Counties\Bucks::class,
        Counties\Chester::class,
        Counties\Cumberland::class,
        Counties\Dauphin::class,
        Counties\Lehigh::class,
        Counties\Montgomery::class,
        Counties\Northampton::class,
        Counties\York::class,
    ];

    /** @return array<string, PaCounty> keyed by county key */
    public static function all(): array
    {
        static $all = null;

        return $all ??= collect(self::DEFINITIONS)
            ->map(fn (string $c) => new $c)
            ->keyBy(fn (PaCounty $d) => $d->key())
            ->all();
    }

    public static function find(string $county): ?PaCounty
    {
        return self::all()[$county] ?? null;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }
}
