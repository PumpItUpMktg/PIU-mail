<?php

namespace App\Support;

/**
 * The states and the area the app works in (config piu.service_area):
 * New Jersey + eastern Pennsylvania.
 */
final class ServiceArea
{
    /** @return list<string> */
    public static function states(): array
    {
        return array_values((array) config('piu.service_area.states', ['NJ']));
    }

    public static function covers(?string $state): bool
    {
        return $state !== null && in_array($state, self::states(), true);
    }

    /** @return array{south: float, west: float, north: float, east: float} */
    public static function box(): array
    {
        $b = (array) config('piu.service_area.box');

        return ['south' => (float) $b['south'], 'west' => (float) $b['west'], 'north' => (float) $b['north'], 'east' => (float) $b['east']];
    }

    /** Google Places locationRestriction rectangle. */
    public static function googleRectangle(): array
    {
        $b = self::box();

        return ['low' => ['latitude' => $b['south'], 'longitude' => $b['west']], 'high' => ['latitude' => $b['north'], 'longitude' => $b['east']]];
    }
}
