import { Head, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import Layout from '../../components/Layout';
import ParcelMap from '../../components/ParcelMap';
import { money } from '../../lib/http';
import type { Criteria, Home, Homes, Mark, Satellite } from '../../lib/types';
import { Legend } from '../Map';

type Area = {
    id: string;
    name: string;
    subdivision: string | null;
    status: string;
    brand: string | null;
    creator: string | null;
    seed_address: string | null;
    seed_parcel_id: string | null;
    criteria: Criteria;
    notes: string | null;
    frequency_cap_days: number;
    created_at: string | null;
    lat: number;
    lng: number;
};

type Props = { area: Area; homes: Homes; seed: Home | null; can: { update: boolean; editSubdivision: boolean; delete: boolean }; mapStyle: string; satellite: Satellite | null };

export default function Show({ area, homes, seed, can, mapStyle, satellite }: Props) {
    const [subdivision, setSubdivision] = useState(area.subdivision ?? '');
    const [notes, setNotes] = useState(area.notes ?? '');

    const marks: Mark[] = useMemo(() => {
        const out: Mark[] = homes.features.map((h) => ({
            feature: h,
            kind: h.properties.included === false ? 'excluded' : h.properties.source === 'manual' ? 'added' : 'suggested',
        }));
        if (seed) out.push({ feature: seed, kind: 'seed' });
        return out;
    }, [homes, seed]);
    const included = homes.features.filter((h) => h.properties.included !== false);
    const sorted = [...homes.features].sort((a, b) => (b.properties.score ?? -1) - (a.properties.score ?? -1));

    const toggle = (home: Home) => {
        if (!can.update) return;
        router.post(`/target-areas/${area.id}/homes`, { parcel_id: home.properties.id, included: home.properties.included === false }, { preserveScroll: true, preserveState: true });
    };

    const onMapClick = (_lat: number, _lng: number, home: Home | null) => {
        if (home && homes.features.some((h) => h.properties.id === home.properties.id)) toggle(home);
    };

    return (
        <Layout>
            <Head title={area.name} />
            <main className="mx-auto max-w-6xl space-y-4 p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="font-mono text-xl font-semibold break-all text-slate-900">{area.name}</h1>
                        <p className="text-sm text-slate-600">
                            {area.brand} · {area.status.replace('_', ' ')} · created by {area.creator} on {area.created_at}
                        </p>
                        <p className="text-sm text-slate-600">
                            Job home: {area.seed_address} · frequency cap {area.frequency_cap_days} days
                        </p>
                    </div>
                    <div className="flex gap-2">
                        <a href={`/target-areas/${area.id}/export`} className="rounded border border-slate-300 bg-white px-3 py-2 text-sm">
                            Download CSV
                        </a>
                        {can.delete && (
                            <button
                                onClick={() => confirm(`Delete ${area.name}?`) && router.delete(`/target-areas/${area.id}`)}
                                className="rounded border border-red-300 bg-white px-3 py-2 text-sm text-red-700"
                            >
                                Delete
                            </button>
                        )}
                    </div>
                </div>

                <div className="grid gap-4 lg:grid-cols-[1fr_22rem]">
                    <div className="space-y-2">
                        <ParcelMap styleUrl={mapStyle} satellite={satellite} center={[area.lat, area.lng]} zoom={16} marks={marks} fitKey={area.id} onClick={onMapClick} className="h-[60dvh] overflow-hidden rounded border border-slate-200" />
                        <Legend />
                    </div>

                    <div className="space-y-4">
                        <section className="rounded border border-slate-200 bg-white p-3 text-sm">
                            <div className="text-2xl font-semibold text-slate-900">{included.length}</div>
                            <div className="text-slate-600">homes will get a "Current Resident" postcard</div>
                            <div className="mt-2 text-xs text-slate-500">
                                Radius {area.criteria.radius_m} m · min score {area.criteria.min_score} · year ±{area.criteria.year_tolerance} · lot ±
                                {Math.round(area.criteria.acreage_tolerance * 100)}% · value ±{Math.round(area.criteria.value_tolerance * 100)}%
                                {area.criteria.owner_occupied_only ? ' · owner-occupied only' : ''}
                            </div>
                        </section>

                        {can.editSubdivision && (
                            <form
                                onSubmit={(e) => (e.preventDefault(), router.patch(`/target-areas/${area.id}`, { subdivision }, { preserveScroll: true }))}
                                className="space-y-2 rounded border border-slate-200 bg-white p-3 text-sm"
                            >
                                <label className="block">
                                    <span className="text-slate-700">Subdivision (renames the area)</span>
                                    <input value={subdivision} onChange={(e) => setSubdivision(e.target.value)} maxLength={60} className="mt-1 w-full rounded border border-slate-300 px-3 py-2" />
                                </label>
                                <button className="rounded bg-slate-900 px-3 py-1.5 text-white">Rename</button>
                            </form>
                        )}

                        <form
                            onSubmit={(e) => (e.preventDefault(), router.patch(`/target-areas/${area.id}`, { notes }, { preserveScroll: true }))}
                            className="space-y-2 rounded border border-slate-200 bg-white p-3 text-sm"
                        >
                            <label className="block">
                                <span className="text-slate-700">Field notes</span>
                                <textarea
                                    value={notes}
                                    onChange={(e) => setNotes(e.target.value)}
                                    disabled={!can.update}
                                    rows={3}
                                    maxLength={2000}
                                    className="mt-1 w-full rounded border border-slate-300 px-3 py-2 disabled:bg-slate-50"
                                />
                            </label>
                            {can.update && <button className="rounded bg-slate-900 px-3 py-1.5 text-white">Save notes</button>}
                        </form>
                    </div>
                </div>

                <section className="overflow-x-auto rounded border border-slate-200 bg-white">
                    <table className="w-full text-left text-sm">
                        <thead className="bg-slate-50 text-slate-600">
                            <tr>
                                <th className="px-3 py-2">Address</th>
                                <th className="px-3 py-2">Town</th>
                                <th className="hidden px-3 py-2 md:table-cell">Home</th>
                                <th className="hidden px-3 py-2 text-right sm:table-cell">Assessed</th>
                                <th className="px-3 py-2 text-right">Score</th>
                                <th className="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {sorted.map((h) => {
                                const p = h.properties;
                                return (
                                    <tr key={p.id} className={p.included === false ? 'text-slate-400' : ''}>
                                        <td className="px-3 py-2">{p.address}</td>
                                        <td className="px-3 py-2">{p.municipality}</td>
                                        <td className="hidden px-3 py-2 md:table-cell">{p.summary}</td>
                                        <td className="hidden px-3 py-2 text-right tabular-nums sm:table-cell">{money(p.net_value)}</td>
                                        <td className="px-3 py-2 text-right tabular-nums">{p.source === 'manual' ? 'added' : Math.round(p.score ?? 0)}</td>
                                        <td className="px-3 py-2 text-right">
                                            {can.update && (
                                                <button onClick={() => toggle(h)} className="text-xs underline">
                                                    {p.included === false ? 'Restore' : 'Remove'}
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </section>
            </main>
        </Layout>
    );
}
