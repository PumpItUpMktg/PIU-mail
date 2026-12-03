import type { Feature, FeatureCollection, MultiPolygon } from 'geojson';

export type HomeProps = {
    id: string;
    address: string | null;
    municipality: string | null;
    zip: string | null;
    county: string;
    year: number | null;
    acres: number | null;
    net_value: number | null;
    owner_occupied: boolean | null;
    summary: string;
    score?: number | null;
    distance_m?: number | null;
    included?: boolean;
    source?: 'suggested' | 'manual';
    /** Relay 03: whether the company may mail this home today. */
    eligibility?: 'eligible' | 'suppressed' | 'recently_mailed' | 'county_off' | null;
    eligibility_detail?: string | null;
};

export type Home = Feature<MultiPolygon, HomeProps>;
export type Homes = FeatureCollection<MultiPolygon, HomeProps> & { zoom_in?: boolean };

export type Criteria = {
    radius_m: number;
    year_tolerance: number;
    acreage_tolerance: number;
    value_tolerance: number;
    min_score: number;
    max_homes: number;
    owner_occupied_only: boolean;
};

export type Brand = { id: string; name: string };

export type SharedProps = {
    auth: { name: string; role: string; company: string | null; isSuperAdmin: boolean; canManageTeam: boolean; isTech: boolean; showBrands: boolean } | null;
    flash: { success: string | null };
};

/** How a home is drawn on top of the plain parcel outlines. */
export type MarkKind = 'seed' | 'suggested' | 'excluded' | 'added' | 'blocked';
export type Mark = { feature: Home; kind: MarkKind };

/** One Google basemap (Map Tiles API). */
export type Tileset = { tiles: string; tileSize: number; session: string; key: string; viewportUrl: string };
/** The Google basemaps the server could open; empty when Google is not configured. */
export type Basemaps = { roadmap?: Tileset; satellite?: Tileset };
