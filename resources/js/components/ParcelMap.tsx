import maplibregl, { type GeoJSONSource, type LngLatLike, type Map as MlMap } from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import { useEffect, useRef, useState } from 'react';
import { getJson } from '../lib/http';
import type { Basemaps, Home, Homes, Mark } from '../lib/types';

/** Parcel outlines load from this zoom (about one neighbourhood on screen). */
const MIN_PARCEL_ZOOM = 15.5;
const EMPTY: Homes = { type: 'FeatureCollection', features: [] };
const MODE_PREF = 'piu:basemap';
type Mode = 'roadmap' | 'satellite';

/** No third-party map: a plain background, Google tiles on top (owner decision: all Google). */
const STYLE = { version: 8 as const, sources: {}, layers: [{ id: 'background', type: 'background' as const, paint: { 'background-color': '#e5e7eb' } }] };

/** Remembered per browser; storage can be unavailable (private mode), so never required. */
function startMode(basemaps: Basemaps): Mode {
    let saved: string | null = null;
    try {
        saved = window.localStorage.getItem(MODE_PREF);
    } catch {
        /* default below */
    }
    if (saved === 'roadmap' && basemaps.roadmap) return 'roadmap';
    return basemaps.satellite ? 'satellite' : 'roadmap';
}

type Props = {
    /** Google road map + satellite tiles (from the server); empty when Google is not configured. */
    basemaps: Basemaps;
    center: [number, number]; // [lat, lng]
    zoom?: number;
    /** Homes drawn on top (seed, suggested, excluded, added). */
    marks: Mark[];
    /** Load every home's outline for the visible area (the create map). */
    showAllParcels?: boolean;
    /** Fit the view to the marks whenever this key changes. */
    fitKey?: string | null;
    flyTo?: { lat: number; lng: number; key: number } | null;
    onClick?: (lat: number, lng: number, home: Home | null) => void;
    className?: string;
};

export default function ParcelMap({ basemaps, center, zoom = 16, marks, showAllParcels = false, fitKey, flyTo, onClick, className }: Props) {
    const container = useRef<HTMLDivElement>(null);
    const mapRef = useRef<MlMap | null>(null);
    const loaded = useRef<Map<string, Home>>(new Map());
    const clickRef = useRef(onClick);
    const [ready, setReady] = useState(false);
    const [hint, setHint] = useState<string | null>(null);
    const [hover, setHover] = useState<Home | null>(null);
    const [mode, setMode] = useState<Mode>(() => startMode(basemaps));
    const [copyright, setCopyright] = useState<string | null>(null);
    clickRef.current = onClick;

    useEffect(() => {
        const map = new maplibregl.Map({
            container: container.current!,
            style: STYLE,
            center: [center[1], center[0]],
            zoom,
            maxZoom: 21,
            attributionControl: false, // Google's credit line is drawn below
        });
        mapRef.current = map;
        map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-right');
        map.addControl(new maplibregl.ScaleControl({ unit: 'imperial' }), 'bottom-left');

        map.on('load', () => {
            // Google basemaps under the parcel outlines; the effect below shows one.
            (Object.entries(basemaps) as [Mode, Basemaps[Mode]][]).forEach(([m, tiles]) => {
                if (!tiles) return;
                map.addSource(`google-${m}`, { type: 'raster', tiles: [tiles.tiles], tileSize: tiles.tileSize, maxzoom: m === 'roadmap' ? 22 : 20 });
                map.addLayer({ id: `google-${m}`, type: 'raster', source: `google-${m}`, layout: { visibility: 'none' } });
            });
            map.addSource('parcels', { type: 'geojson', data: EMPTY, promoteId: 'id' });
            map.addSource('marks', { type: 'geojson', data: EMPTY, promoteId: 'id' });

            map.addLayer({ id: 'parcels-fill', type: 'fill', source: 'parcels', paint: { 'fill-color': '#ffffff', 'fill-opacity': 0.05 } });
            map.addLayer({ id: 'parcels-line', type: 'line', source: 'parcels', paint: { 'line-color': '#475569', 'line-width': 0.6, 'line-opacity': 0.7 } });

            map.addLayer({
                id: 'marks-fill',
                type: 'fill',
                source: 'marks',
                paint: {
                    'fill-color': [
                        'match',
                        ['get', 'kind'],
                        'seed', '#dc2626',
                        'added', '#2563eb',
                        'excluded', '#94a3b8',
                        'blocked', '#7c3aed',
                        // suggested: amber (weak) -> green (strong)
                        ['interpolate', ['linear'], ['coalesce', ['get', 'score'], 0], 50, '#f59e0b', 75, '#84cc16', 95, '#16a34a'],
                    ],
                    'fill-opacity': ['match', ['get', 'kind'], 'excluded', 0.25, 0.6],
                },
            });
            map.addLayer({
                id: 'marks-line',
                type: 'line',
                source: 'marks',
                paint: {
                    'line-color': ['match', ['get', 'kind'], 'seed', '#7f1d1d', 'added', '#1e3a8a', 'excluded', '#64748b', 'blocked', '#4c1d95', '#14532d'],
                    'line-width': ['match', ['get', 'kind'], 'seed', 2.5, 1.2],
                    'line-dasharray': ['match', ['get', 'kind'], 'excluded', ['literal', [2, 2]], ['literal', [1, 0]]],
                },
            });
            setReady(true);
        });

        map.on('click', (e) => {
            const hit = map.queryRenderedFeatures(e.point, { layers: ['marks-fill', 'parcels-fill'] })[0];
            const id = hit?.properties?.id as string | undefined;
            clickRef.current?.(e.lngLat.lat, e.lngLat.lng, id ? (loaded.current.get(id) ?? null) : null);
        });
        map.on('mousemove', (e) => {
            const hit = map.queryRenderedFeatures(e.point, { layers: ['marks-fill', 'parcels-fill'] })[0];
            const id = hit?.properties?.id as string | undefined;
            map.getCanvas().style.cursor = id ? 'pointer' : '';
            setHover(id ? (loaded.current.get(id) ?? null) : null);
        });

        return () => map.remove();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Which Google basemap is shown; outlines go light on imagery.
    useEffect(() => {
        const map = mapRef.current;
        if (!map || !ready) return;
        (Object.keys(basemaps) as Mode[]).forEach((m) => map.setLayoutProperty(`google-${m}`, 'visibility', m === mode ? 'visible' : 'none'));
        const onImagery = mode === 'satellite';
        map.setPaintProperty('parcels-line', 'line-color', onImagery ? '#fef3c7' : '#475569');
        map.setPaintProperty('parcels-line', 'line-opacity', onImagery ? 0.85 : 0.7);
        try {
            window.localStorage.setItem(MODE_PREF, mode);
        } catch {
            /* preference only */
        }
    }, [mode, ready, basemaps]);

    // Google requires its copyright line for the map in view.
    useEffect(() => {
        const map = mapRef.current;
        const tiles = basemaps[mode];
        if (!map || !ready || !tiles) {
            setCopyright(null);
            return;
        }
        let abort: AbortController | null = null;
        const update = () => {
            abort?.abort();
            abort = new AbortController();
            const b = map.getBounds();
            const qs = new URLSearchParams({
                session: tiles.session,
                key: tiles.key,
                zoom: String(Math.round(map.getZoom())),
                north: String(b.getNorth()),
                south: String(b.getSouth()),
                east: String(b.getEast()),
                west: String(b.getWest()),
            });
            fetch(`${tiles.viewportUrl}?${qs}`, { signal: abort.signal })
                .then((r) => (r.ok ? r.json() : null))
                .then((j) => setCopyright(j?.copyright ?? null))
                .catch(() => {});
        };
        map.on('moveend', update);
        update();
        return () => {
            map.off('moveend', update);
            abort?.abort();
        };
    }, [mode, ready, basemaps]);

    // Plain outlines for the visible area.
    useEffect(() => {
        const map = mapRef.current;
        if (!map || !ready || !showAllParcels) return;
        let abort: AbortController | null = null;
        let timer: number | undefined;

        const load = () => {
            abort?.abort();
            if (map.getZoom() < MIN_PARCEL_ZOOM) {
                setHint('Zoom in to see homes');
                return;
            }
            const b = map.getBounds();
            abort = new AbortController();
            getJson<Homes>('/api/parcels', { bbox: [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()].map((n) => n.toFixed(6)).join(',') }, abort.signal)
                .then((fc) => {
                    fc.features.forEach((f) => loaded.current.set(f.properties.id, f));
                    (map.getSource('parcels') as GeoJSONSource).setData(fc);
                    setHint(fc.zoom_in ? 'Zoom in to see every home' : null);
                })
                .catch((e) => e.name !== 'AbortError' && setHint('Could not load homes'));
        };
        const debounced = () => {
            window.clearTimeout(timer);
            timer = window.setTimeout(load, 250);
        };
        map.on('moveend', debounced);
        load();
        return () => {
            map.off('moveend', debounced);
            abort?.abort();
            window.clearTimeout(timer);
        };
    }, [ready, showAllParcels]);

    // Highlighted homes.
    useEffect(() => {
        const map = mapRef.current;
        if (!map || !ready) return;
        marks.forEach((m) => loaded.current.set(m.feature.properties.id, m.feature));
        (map.getSource('marks') as GeoJSONSource).setData({
            type: 'FeatureCollection',
            features: marks.map((m) => ({ ...m.feature, properties: { ...m.feature.properties, kind: m.kind } })),
        });
    }, [marks, ready]);

    useEffect(() => {
        const map = mapRef.current;
        if (!map || !ready || !fitKey || marks.length === 0) return;
        const bounds = new maplibregl.LngLatBounds();
        marks.forEach((m) => m.feature.geometry.coordinates.forEach((poly) => poly[0].forEach((c) => bounds.extend(c as [number, number]))));
        map.fitBounds(bounds, { padding: 48, maxZoom: 18, duration: 600 });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [fitKey, ready]);

    useEffect(() => {
        if (flyTo && mapRef.current) mapRef.current.flyTo({ center: [flyTo.lng, flyTo.lat] as LngLatLike, zoom: Math.max(mapRef.current.getZoom(), 17) });
    }, [flyTo]);

    return (
        <div className={`relative ${className ?? ''}`}>
            {/* Inline style: maplibre-gl.css sets position:relative on this element, which would beat a class and collapse it to 0 px. */}
            <div ref={container} style={{ position: 'absolute', inset: 0 }} />
            {basemaps.roadmap && basemaps.satellite && (
                <div className="absolute top-3 left-3 flex overflow-hidden rounded-md bg-white text-sm shadow">
                    {(['roadmap', 'satellite'] as const).map((m) => (
                        <button
                            key={m}
                            onClick={() => setMode(m)}
                            className={`px-3 py-1.5 ${mode === m ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100'}`}
                        >
                            {m === 'roadmap' ? 'Map' : 'Satellite'}
                        </button>
                    ))}
                </div>
            )}
            {!basemaps.roadmap && !basemaps.satellite && (
                <div className="pointer-events-none absolute top-3 left-3 rounded bg-amber-100 px-3 py-1.5 text-sm text-amber-900 shadow">
                    Map imagery is unavailable right now. Homes still show and work.
                </div>
            )}
            {basemaps[mode] && (
                <div className="pointer-events-none absolute right-12 bottom-1 max-w-[60%] truncate rounded bg-white/80 px-1.5 text-[10px] text-slate-700">
                    <span className="font-semibold">Google Maps</span>
                    {copyright ? ` · ${copyright}` : ''}
                </div>
            )}
            {hint && (
                <div className="pointer-events-none absolute top-3 left-1/2 -translate-x-1/2 rounded-full bg-slate-900/80 px-3 py-1 text-sm text-white">{hint}</div>
            )}
            {hover && (
                <div className="pointer-events-none absolute bottom-8 left-3 max-w-xs rounded-md bg-white/95 p-2 text-xs shadow">
                    <div className="font-medium text-slate-900">{hover.properties.address ?? 'No address'}</div>
                    <div className="text-slate-600">{hover.properties.municipality}</div>
                    <div className="mt-1 text-slate-700">{hover.properties.summary || 'No building details'}</div>
                    {hover.properties.score != null && <div className="mt-1 font-medium text-green-700">Lookalike score {Math.round(hover.properties.score)}</div>}
                    {hover.properties.eligibility && hover.properties.eligibility !== 'eligible' && (
                        <div className="mt-1 font-medium text-violet-700">Won't be mailed: {hover.properties.eligibility_detail}</div>
                    )}
                </div>
            )}
        </div>
    );
}
