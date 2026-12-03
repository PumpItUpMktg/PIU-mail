import { Head, router } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import Layout from '../components/Layout';
import ParcelMap from '../components/ParcelMap';
import { getJson, HttpError, money } from '../lib/http';
import type { Basemaps, Brand, Criteria, Home, Homes, Mark } from '../lib/types';

type Props = {
    brands: Brand[];
    defaults: Criteria;
    canCreate: boolean;
    basemaps: Basemaps;
    addressAutocomplete: boolean;
    center: [number, number];
    /** Opened from the Joby jobs inbox: the job's home, brand and label. */
    start: { feature: Home; joby_job_id: string; brand_id: string | null; label: string } | null;
};

type Preview = { name: string | null; criteria: Criteria; seed: Home | null; homes: Homes; blocked: { eligible: number; suppressed: number; recently_mailed: number; county_off?: number } };
type Found = { lat: number; lng: number; feature: Home | null; residential: boolean };

export default function MapPage({ brands, defaults, canCreate, basemaps, addressAutocomplete, center, start }: Props) {
    const [brandId, setBrandId] = useState(start?.brand_id && brands.some((b) => b.id === start.brand_id) ? start.brand_id : (brands[0]?.id ?? ''));
    const [seed, setSeed] = useState<Home | null>(start?.feature ?? null);
    const [jobyJobId, setJobyJobId] = useState<string | null>(start?.joby_job_id ?? null);
    const [criteria, setCriteria] = useState<Criteria>(defaults);
    const [subdivision, setSubdivision] = useState('');
    const [notes, setNotes] = useState('');
    const [preview, setPreview] = useState<Preview | null>(null);
    const [excluded, setExcluded] = useState<Set<string>>(new Set());
    const [added, setAdded] = useState<Map<string, Home>>(new Map());
    const [busy, setBusy] = useState(false);
    const [saving, setSaving] = useState(false);
    const [message, setMessage] = useState<string | null>(null);
    const [flyTo, setFlyTo] = useState<{ lat: number; lng: number; key: number } | null>(null);
    const [fitKey, setFitKey] = useState<string | null>(null);
    const [panelOpen, setPanelOpen] = useState(true);

    // Re-score whenever the seed or settings change (debounced, latest wins).
    const abort = useRef<AbortController | null>(null);
    useEffect(() => {
        if (!seed) return;
        const t = window.setTimeout(() => {
            abort.current?.abort();
            abort.current = new AbortController();
            setBusy(true);
            getJson<Preview>('/api/lookalikes', { parcel_id: seed.properties.id, brand_id: brandId, subdivision, ...criteria }, abort.current.signal)
                .then((p) => {
                    setPreview(p);
                    setMessage(p.homes.features.length === 0 ? 'No lookalikes with these settings. Try a bigger radius or a lower minimum score.' : null);
                })
                .catch((e) => e.name !== 'AbortError' && setMessage(e.message))
                .finally(() => setBusy(false));
        }, 350);
        return () => window.clearTimeout(t);
    }, [seed, brandId, subdivision, criteria]);

    // Fit to the results once per seed.
    useEffect(() => {
        if (seed && preview?.seed?.id === seed.properties.id) setFitKey(seed.properties.id);
    }, [preview, seed]);

    const suggested = preview?.homes.features ?? [];
    const included = suggested.filter((h) => !excluded.has(h.properties.id)).length + added.size;

    const marks: Mark[] = useMemo(() => {
        const out: Mark[] = suggested.map((h) => ({
            feature: h,
            kind: excluded.has(h.properties.id) ? 'excluded' : isBlocked(h) ? 'blocked' : 'suggested',
        }));
        added.forEach((h) => out.push({ feature: h, kind: 'added' }));
        if (seed) out.push({ feature: seed, kind: 'seed' });
        return out;
    }, [suggested, excluded, added, seed]);

    const pick = (found: Found) => {
        if (!found.feature) return;
        setSeed(found.feature);
        setExcluded(new Set());
        setAdded(new Map());
        setPreview(null);
        setMessage(found.residential ? null : 'Heads up: this parcel is not a single-family home.');
    };

    const onMapClick = async (lat: number, lng: number, home: Home | null) => {
        if (!canCreate) return;
        if (!seed) {
            try {
                pick(await getJson<Found>('/api/parcels/at', { lat, lng }));
            } catch (e) {
                setMessage(e instanceof HttpError && e.status === 404 ? 'No home there. Click on a house.' : (e as Error).message);
            }
            return;
        }
        if (!home || home.properties.id === seed.properties.id) return;
        const id = home.properties.id;
        if (suggested.some((h) => h.properties.id === id)) {
            setExcluded((s) => {
                const n = new Set(s);
                if (n.has(id)) n.delete(id);
                else n.add(id);
                return n;
            });
        } else {
            setAdded((m) => {
                const n = new Map(m);
                if (n.has(id)) n.delete(id);
                else n.set(id, home);
                return n;
            });
        }
    };

    const locate = () => {
        if (!navigator.geolocation) return setMessage('This device cannot share its location.');
        navigator.geolocation.getCurrentPosition(
            async ({ coords }) => {
                setFlyTo({ lat: coords.latitude, lng: coords.longitude, key: Date.now() });
                try {
                    pick(await getJson<Found>('/api/parcels/at', { lat: coords.latitude, lng: coords.longitude }));
                } catch {
                    setMessage('No home right at your location. Tap the house on the map.');
                }
            },
            () => setMessage('Location permission was denied.'),
            { enableHighAccuracy: true, timeout: 10000 },
        );
    };

    const reset = () => {
        setJobyJobId(null);
        setSeed(null);
        setPreview(null);
        setExcluded(new Set());
        setAdded(new Map());
        setMessage(null);
        setFitKey(null);
    };

    const save = () => {
        if (!seed || !brandId) return;
        setSaving(true);
        router.post(
            '/target-areas',
            {
                brand_id: brandId,
                parcel_id: seed.properties.id,
                subdivision,
                notes,
                ...criteria,
                joby_job_id: jobyJobId,
                excluded: [...excluded],
                added: [...added.keys()],
            },
            {
                onError: (errors) => setMessage(Object.values(errors)[0] ?? 'Could not save.'),
                onFinish: () => setSaving(false),
            },
        );
    };

    const set = <K extends keyof Criteria>(key: K, value: Criteria[K]) => setCriteria((c) => ({ ...c, [key]: value }));

    return (
        <Layout full>
            <Head title="New Target Area" />
            <div className="flex h-full flex-col md:flex-row">
                <ParcelMap
                    basemaps={basemaps}
                    center={center}
                    zoom={16}
                    marks={marks}
                    showAllParcels
                    fitKey={fitKey}
                    flyTo={flyTo}
                    onClick={onMapClick}
                    className="min-h-[55dvh] flex-1 md:min-h-0"
                />

                <aside className="flex w-full flex-col overflow-y-auto border-t border-slate-200 bg-white md:w-96 md:border-t-0 md:border-l">
                    <button onClick={() => setPanelOpen((o) => !o)} className="px-4 py-2 text-left text-sm font-medium text-slate-600 md:hidden">
                        {panelOpen ? 'Hide details ▾' : 'Show details ▴'}
                    </button>
                    <div className={`space-y-5 p-4 ${panelOpen ? '' : 'hidden md:block'}`}>
                        {!canCreate && <p className="text-sm text-slate-600">You can view Target Areas but not create them.</p>}

                        {message && <p className="rounded bg-amber-50 px-3 py-2 text-sm text-amber-900">{message}</p>}

                        {!seed ? (
                            <section className="space-y-3">
                                <h2 className="font-semibold text-slate-900">1. Pick the job's home</h2>
                                <p className="text-sm text-slate-600">Click the house on the map, search its address, or use your location.</p>
                                {addressAutocomplete && (
                                    <GoogleAddressSearch
                                        onPick={(f) => (pick(f), setFlyTo({ lat: f.lat, lng: f.lng, key: Date.now() }))}
                                        onMiss={setMessage}
                                    />
                                )}
                                {addressAutocomplete ? (
                                    <details className="text-sm">
                                        <summary className="cursor-pointer text-slate-500">Search the assessor's records instead</summary>
                                        <div className="mt-2">
                                            <AddressSearch onPick={(f) => (pick(f), setFlyTo({ lat: f.lat, lng: f.lng, key: Date.now() }))} />
                                        </div>
                                    </details>
                                ) : (
                                    <AddressSearch onPick={(f) => (pick(f), setFlyTo({ lat: f.lat, lng: f.lng, key: Date.now() }))} />
                                )}
                                <button onClick={locate} className="w-full rounded border border-slate-300 px-3 py-2 text-sm">
                                    Use my location
                                </button>
                            </section>
                        ) : (
                            <>
                                <section>
                                    <div className="flex items-start justify-between gap-2">
                                        <div>
                                            <div className="text-xs font-medium tracking-wide text-red-700 uppercase">Job home</div>
                                            {jobyJobId && start && <div className="text-xs text-slate-500">From Joby: {start.label}</div>}
                                            <div className="font-semibold text-slate-900">{seed.properties.address ?? 'No address'}</div>
                                            <div className="text-sm text-slate-600">
                                                {seed.properties.municipality} {seed.properties.zip}
                                            </div>
                                            <div className="mt-1 text-sm text-slate-700">{seed.properties.summary || 'No building details on file'}</div>
                                            <div className="text-sm text-slate-500">Assessed {money(seed.properties.net_value)}</div>
                                        </div>
                                        <button onClick={reset} className="text-sm whitespace-nowrap text-slate-500 underline">
                                            Change
                                        </button>
                                    </div>
                                </section>

                                <section className="space-y-3">
                                    <h2 className="font-semibold text-slate-900">2. Lookalike homes</h2>
                                    <div className="text-sm text-slate-700">
                                        {busy ? 'Scoring…' : `${included} homes selected`}
                                        {excluded.size > 0 && ` · ${excluded.size} removed`}
                                        {added.size > 0 && ` · ${added.size} added`}
                                    </div>
                                    {preview && preview.blocked.suppressed + preview.blocked.recently_mailed + (preview.blocked.county_off ?? 0) > 0 && (
                                        <p className="rounded bg-violet-50 px-3 py-2 text-xs text-violet-900">
                                            {(preview.blocked.county_off ?? 0) > 0 && `${preview.blocked.county_off} in a county where mailing isn't switched on yet. `}
                                            {preview.blocked.suppressed > 0 && `${preview.blocked.suppressed} on the do-not-mail list. `}
                                            {preview.blocked.recently_mailed > 0 && `${preview.blocked.recently_mailed} mailed by your company in the last 90 days. `}
                                            They stay in the area but won't be mailed.
                                        </p>
                                    )}
                                    <MatchGroups
                                        homes={[...suggested.map((h) => ({ home: h, selected: !excluded.has(h.properties.id) })), ...[...added.values()].map((h) => ({ home: h, selected: true, added: true }))]}
                                        onSet={(ids, on) => {
                                            setExcluded((s) => {
                                                const n = new Set(s);
                                                ids.forEach((id) => (on ? n.delete(id) : n.add(id)));
                                                return n;
                                            });
                                            if (!on)
                                                setAdded((m) => {
                                                    const n = new Map(m);
                                                    ids.forEach((id) => n.delete(id));
                                                    return n;
                                                });
                                        }}
                                    />
                                    <Legend />
                                    <p className="text-xs text-slate-500">Click a coloured home to remove it (click again to restore). Click any other home to add it.</p>

                                    <Slider label="Radius" value={criteria.radius_m} min={100} max={3000} step={50} display={`${criteria.radius_m} m`} onChange={(v) => set('radius_m', v)} />
                                    <Slider label="Min score" value={criteria.min_score} min={0} max={100} step={5} display={`${criteria.min_score}`} onChange={(v) => set('min_score', v)} />
                                    <Slider label="Year built ±" value={criteria.year_tolerance} min={1} max={30} step={1} display={`${criteria.year_tolerance} yrs`} onChange={(v) => set('year_tolerance', v)} />
                                    <Slider
                                        label="Lot size ±"
                                        value={Math.round(criteria.acreage_tolerance * 100)}
                                        min={5}
                                        max={100}
                                        step={5}
                                        display={`${Math.round(criteria.acreage_tolerance * 100)}%`}
                                        onChange={(v) => set('acreage_tolerance', v / 100)}
                                    />
                                    <Slider
                                        label="Value ± (same town)"
                                        value={Math.round(criteria.value_tolerance * 100)}
                                        min={5}
                                        max={100}
                                        step={5}
                                        display={`${Math.round(criteria.value_tolerance * 100)}%`}
                                        onChange={(v) => set('value_tolerance', v / 100)}
                                    />
                                    <Slider label="Max homes" value={criteria.max_homes} min={10} max={1000} step={10} display={`${criteria.max_homes}`} onChange={(v) => set('max_homes', v)} />
                                    <label className="flex items-center gap-2 text-sm text-slate-700">
                                        <input type="checkbox" checked={criteria.owner_occupied_only} onChange={(e) => set('owner_occupied_only', e.target.checked)} />
                                        Owner-occupied homes only
                                    </label>
                                </section>

                                {canCreate && (
                                    <section className="space-y-3">
                                        <h2 className="font-semibold text-slate-900">3. Save</h2>
                                        {brands.length > 1 && (
                                            <label className="block text-sm">
                                                <span className="text-slate-700">Brand</span>
                                                <select value={brandId} onChange={(e) => setBrandId(e.target.value)} className="mt-1 w-full rounded border border-slate-300 px-2 py-2">
                                                    {brands.map((b) => (
                                                        <option key={b.id} value={b.id}>
                                                            {b.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </label>
                                        )}
                                        <label className="block text-sm">
                                            <span className="text-slate-700">Subdivision (optional)</span>
                                            <input
                                                value={subdivision}
                                                onChange={(e) => setSubdivision(e.target.value)}
                                                placeholder="e.g. Heritage Hills"
                                                maxLength={60}
                                                className="mt-1 w-full rounded border border-slate-300 px-3 py-2"
                                            />
                                        </label>
                                        <label className="block text-sm">
                                            <span className="text-slate-700">Field notes</span>
                                            <textarea value={notes} onChange={(e) => setNotes(e.target.value)} rows={3} maxLength={2000} className="mt-1 w-full rounded border border-slate-300 px-3 py-2" />
                                        </label>
                                        {preview?.name && (
                                            <div className="text-sm text-slate-700">
                                                Will be saved as <span className="font-mono font-semibold">{preview.name}</span>
                                            </div>
                                        )}
                                        <button
                                            onClick={save}
                                            disabled={saving || busy || included === 0 || !brandId}
                                            className="w-full rounded bg-slate-900 px-4 py-2 font-medium text-white disabled:opacity-50"
                                        >
                                            {saving ? 'Saving…' : `Save draft (${included} homes)`}
                                        </button>
                                    </section>
                                )}
                            </>
                        )}
                    </div>
                </aside>
            </div>
        </Layout>
    );
}

type Suggestion = { place_id: string; text: string };

/**
 * Google address autocomplete (New Jersey). One search = one Google billing
 * session (a new token after each pick), so the suggestions are free and
 * only the final lookup is billed. The server turns the address into our home.
 */
function GoogleAddressSearch({ onPick, onMiss }: { onPick: (f: Found) => void; onMiss: (message: string) => void }) {
    const [q, setQ] = useState('');
    const [items, setItems] = useState<Suggestion[]>([]);
    const [active, setActive] = useState(0);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const session = useRef<string>(crypto.randomUUID());
    const abort = useRef<AbortController | null>(null);

    useEffect(() => {
        if (q.trim().length < 3) {
            setItems([]);
            return;
        }
        const t = window.setTimeout(() => {
            abort.current?.abort();
            abort.current = new AbortController();
            getJson<{ suggestions: Suggestion[] }>('/api/places/suggest', { q, session: session.current }, abort.current.signal)
                .then((r) => (setItems(r.suggestions), setActive(0), setError(null)))
                .catch((e) => e.name !== 'AbortError' && setError(e.message));
        }, 250);
        return () => window.clearTimeout(t);
    }, [q]);

    const choose = async (s: Suggestion) => {
        setItems([]);
        setQ(s.text);
        setBusy(true);
        const token = session.current;
        session.current = crypto.randomUUID(); // the pick ends this billing session
        try {
            onPick(await getJson<Found>('/api/places/pick', { place_id: s.place_id, session: token }));
        } catch (e) {
            onMiss((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="relative">
            <input
                value={q}
                onChange={(e) => setQ(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'ArrowDown') (e.preventDefault(), setActive((a) => Math.min(a + 1, items.length - 1)));
                    if (e.key === 'ArrowUp') (e.preventDefault(), setActive((a) => Math.max(a - 1, 0)));
                    if (e.key === 'Enter' && items[active]) (e.preventDefault(), choose(items[active]));
                    if (e.key === 'Escape') setItems([]);
                }}
                placeholder="Start typing the job's address"
                autoComplete="off"
                className="w-full rounded border border-slate-300 px-3 py-2 text-sm"
                aria-label="Job address"
            />
            {busy && <p className="mt-1 text-xs text-slate-500">Finding the home…</p>}
            {error && <p className="mt-1 text-sm text-red-700">{error}</p>}
            {items.length > 0 && (
                <ul className="absolute z-10 mt-1 w-full overflow-hidden rounded border border-slate-200 bg-white text-sm shadow-lg">
                    {items.map((s, i) => (
                        <li key={s.place_id}>
                            <button
                                type="button"
                                onMouseDown={(e) => (e.preventDefault(), choose(s))}
                                className={`w-full px-3 py-2 text-left ${i === active ? 'bg-slate-100' : 'hover:bg-slate-50'}`}
                            >
                                {s.text}
                            </button>
                        </li>
                    ))}
                    <li className="px-3 py-1 text-right text-[10px] text-slate-500">powered by Google</li>
                </ul>
            )}
        </div>
    );
}

function AddressSearch({ onPick }: { onPick: (f: Found) => void }) {
    const [street, setStreet] = useState('');
    const [place, setPlace] = useState('');
    const [results, setResults] = useState<Found[] | null>(null);
    const [error, setError] = useState<string | null>(null);

    const search = async (e: FormEvent) => {
        e.preventDefault();
        setError(null);
        const zip = /^\d{5}$/.test(place.trim()) ? place.trim() : null;
        try {
            const r = await getJson<{ results: Found[] }>('/api/parcels/search', { street, zip, town: zip ? null : place });
            setResults(r.results);
            if (r.results.length === 1) onPick(r.results[0]);
        } catch (err) {
            setError((err as Error).message);
        }
    };

    return (
        <form onSubmit={search} className="space-y-2">
            <input value={street} onChange={(e) => setStreet(e.target.value)} placeholder="12 Main St" className="w-full rounded border border-slate-300 px-3 py-2 text-sm" required />
            <div className="flex gap-2">
                <input value={place} onChange={(e) => setPlace(e.target.value)} placeholder="ZIP or town" className="min-w-0 flex-1 rounded border border-slate-300 px-3 py-2 text-sm" required />
                <button className="rounded bg-slate-900 px-3 py-2 text-sm text-white">Find</button>
            </div>
            {error && <p className="text-sm text-red-700">{error}</p>}
            {results && results.length === 0 && <p className="text-sm text-slate-600">No home with that address. Check the town (assessor name, e.g. "Parsippany-Troy Hills Twp") or use the ZIP.</p>}
            {results && results.length > 1 && (
                <ul className="divide-y divide-slate-100 rounded border border-slate-200 text-sm">
                    {results.map((r) => (
                        <li key={r.feature?.id as string}>
                            <button type="button" onClick={() => onPick(r)} className="w-full px-3 py-2 text-left hover:bg-slate-50">
                                {r.feature?.properties.address} · {r.feature?.properties.municipality}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </form>
    );
}

function Slider(props: { label: string; value: number; min: number; max: number; step: number; display: string; onChange: (v: number) => void }) {
    return (
        <label className="block text-sm">
            <span className="flex justify-between text-slate-700">
                <span>{props.label}</span>
                <span className="font-medium">{props.display}</span>
            </span>
            <input
                type="range"
                min={props.min}
                max={props.max}
                step={props.step}
                value={props.value}
                onChange={(e) => props.onChange(Number(e.target.value))}
                className="w-full accent-slate-900"
            />
        </label>
    );
}

export const isBlocked = (h: Home) => !!h.properties.eligibility && h.properties.eligibility !== 'eligible';

export function Legend() {
    const item = (color: string, label: string, dashed = false) => (
        <span className="flex items-center gap-1">
            <span className={`inline-block h-3 w-3 rounded-sm ${dashed ? 'border border-dashed border-slate-500' : ''}`} style={{ background: color }} />
            {label}
        </span>
    );
    return (
        <div className="flex flex-wrap gap-x-3 gap-y-1 text-xs text-slate-600">
            {item('#dc2626', 'Job home')}
            {item('#16a34a', 'Strong match')}
            {item('#84cc16', 'Good match')}
            {item('#f59e0b', 'Weaker match')}
            {item('#2563eb', 'Added')}
            {item('#7c3aed', "Won't be mailed")}
            {item('#cbd5e1', 'Removed', true)}
        </div>
    );
}

/** Match strength groups, by score (the map colours: amber 50 -> lime 75 -> green 95). */
export const MATCH_GROUPS = [
    { key: 'strong', label: 'Strong match', hint: '85+', color: '#16a34a' },
    { key: 'good', label: 'Good match', hint: '70-84', color: '#84cc16' },
    { key: 'weaker', label: 'Weaker match', hint: 'under 70', color: '#f59e0b' },
    { key: 'blocked', label: "Won't be mailed", hint: 'do-not-mail / mailed recently', color: '#7c3aed' },
    { key: 'added', label: 'Added by hand', hint: '', color: '#2563eb' },
] as const;
type GroupKey = (typeof MATCH_GROUPS)[number]['key'];

export function matchGroup(h: Home, added = false): GroupKey {
    if (isBlocked(h)) return 'blocked';
    if (added || h.properties.source === 'manual') return 'added';
    const s = h.properties.score ?? 0;
    return s >= 85 ? 'strong' : s >= 70 ? 'good' : 'weaker';
}

/** "All / None" per match group, so whole groups can be kept or dropped at once. */
export function MatchGroups({ homes, onSet, disabled = false }: { homes: { home: Home; selected: boolean; added?: boolean }[]; onSet: (ids: string[], include: boolean) => void; disabled?: boolean }) {
    const groups = MATCH_GROUPS.map((g) => {
        const rows = homes.filter((r) => matchGroup(r.home, r.added) === g.key);
        return { ...g, rows, selected: rows.filter((r) => r.selected).length };
    }).filter((g) => g.rows.length > 0);
    if (groups.length === 0) return null;
    const ids = (rows: { home: Home }[]) => rows.map((r) => r.home.properties.id);
    const btn = 'rounded border border-slate-300 px-2 py-0.5 text-xs hover:bg-slate-50 disabled:opacity-40';

    return (
        <div className="divide-y divide-slate-100 rounded border border-slate-200 bg-white text-sm">
            {groups.map((g) => (
                <div key={g.key} className="flex items-center gap-2 px-2 py-1.5">
                    <span className="inline-block h-3 w-3 shrink-0 rounded-sm" style={{ background: g.color }} />
                    <div className="min-w-0 flex-1">
                        <div className="text-slate-900">{g.label}</div>
                        <div className="text-xs text-slate-500">
                            {g.selected} of {g.rows.length} selected{g.hint && ` · ${g.hint}`}
                        </div>
                    </div>
                    <button type="button" className={btn} disabled={disabled || g.selected === g.rows.length} onClick={() => onSet(ids(g.rows.filter((r) => !r.selected)), true)}>
                        All
                    </button>
                    <button type="button" className={btn} disabled={disabled || g.selected === 0} onClick={() => onSet(ids(g.rows.filter((r) => r.selected)), false)}>
                        None
                    </button>
                </div>
            ))}
        </div>
    );
}
