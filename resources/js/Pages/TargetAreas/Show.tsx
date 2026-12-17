import { Head, router, usePage } from '@inertiajs/react';
import { useShowBrands } from '../../lib/brands';
import { useMemo, useState } from 'react';
import Layout from '../../components/Layout';
import ParcelMap from '../../components/ParcelMap';
import { money } from '../../lib/http';
import type { Basemaps, Criteria, Home, Homes, Mark } from '../../lib/types';
import { isBlocked, Legend, MatchGroups } from '../Map';
import MailingPanel, { type DesignOption, type MailingRow } from '../../components/MailingPanel';
import OwnerNamesPanel, { type Owners } from '../../components/OwnerNamesPanel';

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
    approver: string | null;
    approved_at: string | null;
    auto: {
        source: 'joby' | 'website_visitor';
        visited: string | null;
        home: string | null;
        town: string | null;
        job: string | number | null;
        paid: number;
        homes: number;
        trace: string;
        emails: string;
        phones: string;
    } | null;
};

type Check = { eligible: number; suppressed: number; recently_mailed: number; county_off?: number; as_of: string };
type Event = { event: string; user: string | null; note: string | null; at: string | null };
type Can = {
    update: boolean;
    editSubdivision: boolean;
    delete: boolean;
    submit: boolean;
    approve: boolean;
    sendBack: boolean;
    archive: boolean;
    mail: boolean;
    owners: boolean;
};

const STATUS: Record<string, { label: string; cls: string }> = {
    draft: { label: 'Draft', cls: 'bg-slate-100 text-slate-700' },
    pending_approval: { label: 'Awaiting approval', cls: 'bg-amber-100 text-amber-900' },
    approved: { label: 'Approved', cls: 'bg-green-100 text-green-800' },
    archived: { label: 'Archived', cls: 'bg-slate-200 text-slate-600' },
};

type Props = {
    area: Area;
    homes: Homes;
    seed: Home | null;
    can: Can;
    check: Check;
    history: Event[];
    basemaps: Basemaps;
    mailings: MailingRow[];
    designs: DesignOption[];
    lob: { configured: boolean; test_mode: boolean };
    owners: Owners;
};

export default function Show({ area, homes, seed, can, check, history, basemaps, mailings, designs, lob, owners }: Props) {
    const showBrands = useShowBrands();
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [sendingBack, setSendingBack] = useState(false);
    const [reason, setReason] = useState('');
    const [subdivision, setSubdivision] = useState(area.subdivision ?? '');
    const [notes, setNotes] = useState(area.notes ?? '');

    const marks: Mark[] = useMemo(() => {
        const out: Mark[] = homes.features.map((h) => ({
            feature: h,
            kind: h.properties.included === false ? 'excluded' : isBlocked(h) ? 'blocked' : h.properties.source === 'manual' ? 'added' : 'suggested',
        }));
        if (seed) out.push({ feature: seed, kind: 'seed' });
        return out;
    }, [homes, seed]);
    const included = homes.features.filter((h) => h.properties.included !== false);
    const sorted = [...homes.features].sort((a, b) => (b.properties.score ?? -1) - (a.properties.score ?? -1));

    const toggle = (home: Home) => {
        if (!can.update) return;
        router.post(
            `/target-areas/${area.id}/homes`,
            { parcel_id: home.properties.id, included: home.properties.included === false },
            { preserveScroll: true, preserveState: true },
        );
    };

    const setMany = (ids: string[], include: boolean) => {
        if (!can.update || ids.length === 0) return;
        router.post(`/target-areas/${area.id}/homes`, { parcel_ids: ids, included: include }, { preserveScroll: true, preserveState: true });
    };

    const act = (action: string, data: Record<string, string> = {}) =>
        router.post(`/target-areas/${area.id}/${action}`, data, { preserveScroll: true, onSuccess: () => (setSendingBack(false), setReason('')) });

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
                        <p className="flex flex-wrap items-center gap-2 text-sm text-slate-600">
                            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${STATUS[area.status]?.cls ?? ''}`}>
                                {STATUS[area.status]?.label ?? area.status}
                            </span>
                            {showBrands && `${area.brand} · `}created by {area.creator} on {area.created_at}
                            {area.approver && ` · approved by ${area.approver} on ${area.approved_at}`}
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

                {(can.submit || can.approve || can.sendBack || can.archive || errors.status) && (
                    <section className="flex flex-wrap items-center gap-2 rounded border border-slate-200 bg-white p-3 text-sm">
                        {errors.status && <span className="w-full text-red-700">{errors.status}</span>}
                        {can.submit && (
                            <button onClick={() => act('submit')} className="rounded bg-slate-900 px-3 py-1.5 text-white">
                                Submit for approval
                            </button>
                        )}
                        {can.approve && (
                            <button
                                onClick={() => confirm(`Approve ${area.name}? It can't be edited afterwards.`) && act('approve')}
                                className="rounded bg-green-700 px-3 py-1.5 text-white"
                            >
                                Approve
                            </button>
                        )}
                        {can.sendBack && !sendingBack && (
                            <button onClick={() => setSendingBack(true)} className="rounded border border-slate-300 px-3 py-1.5">
                                Send back…
                            </button>
                        )}
                        {sendingBack && (
                            <form onSubmit={(e) => (e.preventDefault(), act('send-back', { note: reason }))} className="flex w-full flex-wrap gap-2">
                                <input
                                    value={reason}
                                    onChange={(e) => setReason(e.target.value)}
                                    placeholder="What needs to change?"
                                    className="min-w-0 flex-1 rounded border border-slate-300 px-3 py-1.5"
                                    autoFocus
                                    required
                                />
                                <button className="rounded bg-slate-900 px-3 py-1.5 text-white">Send back</button>
                                <button type="button" onClick={() => setSendingBack(false)} className="px-2 text-slate-600">
                                    Cancel
                                </button>
                            </form>
                        )}
                        {errors.note && <span className="w-full text-red-700">{errors.note}</span>}
                        {can.archive && (
                            <button
                                onClick={() => confirm(`Archive ${area.name}?`) && act('archive')}
                                className="rounded border border-slate-300 px-3 py-1.5"
                            >
                                Archive
                            </button>
                        )}
                        {area.status === 'draft' && !can.approve && (
                            <span className="text-slate-500">Office approves before anything is mailed.</span>
                        )}
                    </section>
                )}

                <div className="grid gap-4 lg:grid-cols-[1fr_22rem]">
                    <div className="space-y-2">
                        <ParcelMap
                            basemaps={basemaps}
                            center={[area.lat, area.lng]}
                            zoom={16}
                            marks={marks}
                            fitKey={area.id}
                            onClick={onMapClick}
                            className="h-[60dvh] overflow-hidden rounded border border-slate-200"
                        />
                        <Legend />
                        {can.update && (
                            <MatchGroups
                                homes={homes.features.map((h) => ({ home: h, selected: h.properties.included !== false }))}
                                onSet={setMany}
                            />
                        )}
                    </div>

                    <div className="space-y-4">
                        <section className="rounded border border-slate-200 bg-white p-3 text-sm">
                            <div className="text-2xl font-semibold text-slate-900">{check.eligible}</div>
                            <div className="text-slate-600">homes can get a "Current Resident" postcard today</div>
                            {check.suppressed + check.recently_mailed + (check.county_off ?? 0) > 0 && (
                                <ul className="mt-2 space-y-0.5 text-violet-800">
                                    {(check.county_off ?? 0) > 0 && <li>{check.county_off} in a county where mailing isn't switched on yet</li>}
                                    {check.suppressed > 0 && <li>{check.suppressed} on the do-not-mail list</li>}
                                    {check.recently_mailed > 0 && (
                                        <li>
                                            {check.recently_mailed} mailed by your company in the last {area.frequency_cap_days} days
                                        </li>
                                    )}
                                </ul>
                            )}
                            <div className="mt-1 text-xs text-slate-500">
                                {included.length} homes in the area · checked {check.as_of}
                            </div>
                            <div className="mt-2 text-xs text-slate-500">
                                Radius {area.criteria.radius_m} m · min score {area.criteria.min_score} · year ±{area.criteria.year_tolerance} · lot ±
                                {Math.round(area.criteria.acreage_tolerance * 100)}% · value ±{Math.round(area.criteria.value_tolerance * 100)}%
                                {area.criteria.owner_occupied_only ? ' · owner-occupied only' : ''}
                            </div>
                        </section>

                        {can.editSubdivision && (
                            <form
                                onSubmit={(e) => (
                                    e.preventDefault(),
                                    router.patch(`/target-areas/${area.id}`, { subdivision }, { preserveScroll: true })
                                )}
                                className="space-y-2 rounded border border-slate-200 bg-white p-3 text-sm"
                            >
                                <label className="block">
                                    <span className="text-slate-700">Subdivision (renames the area)</span>
                                    <input
                                        value={subdivision}
                                        onChange={(e) => setSubdivision(e.target.value)}
                                        maxLength={60}
                                        className="mt-1 w-full rounded border border-slate-300 px-3 py-2"
                                    />
                                </label>
                                <button className="rounded bg-slate-900 px-3 py-1.5 text-white">Rename</button>
                            </form>
                        )}

                        {area.auto && (
                            <section className="space-y-1 rounded border border-sky-200 bg-sky-50 p-3 text-sm text-slate-800">
                                {area.auto.source === 'website_visitor' ? (
                                    <p className="font-medium">
                                        Made automatically from a website visitor
                                        {area.auto.visited ? ` on ${area.auto.visited}` : ''}: their home
                                        {area.auto.home ? ` at ${area.auto.home}` : ''}
                                        {area.auto.town ? `, ${area.auto.town}` : ''}, plus {area.auto.homes} look-alike homes.
                                    </p>
                                ) : (
                                    <p className="font-medium">
                                        Made automatically from Joby job #{area.auto.job} ($
                                        {area.auto.paid.toLocaleString(undefined, { maximumFractionDigits: 0 })} paid) with {area.auto.homes} homes.
                                    </p>
                                )}
                                <p>Owner trace: {area.auto.trace}</p>
                                <p>Email check: {area.auto.emails}</p>
                                <p>Phone check: {area.auto.phones}</p>
                                <p className="text-slate-600">
                                    Edit the homes, review owner names, then approve and send. Nothing is mailed by itself.
                                </p>
                            </section>
                        )}

                        {(can.owners || owners.named > 0) && <OwnerNamesPanel areaId={area.id} owners={owners} canUpload={can.owners} />}

                        {(area.status === 'approved' || mailings.length > 0) && (
                            <MailingPanel areaId={area.id} canMail={can.mail} mailings={mailings} designs={designs} lob={lob} />
                        )}

                        {history.length > 0 && (
                            <section className="rounded border border-slate-200 bg-white p-3 text-sm">
                                <h2 className="mb-2 font-medium text-slate-900">History</h2>
                                <ol className="space-y-1.5">
                                    {history.map((h, i) => (
                                        <li key={i} className="text-slate-700">
                                            <span className="font-medium">{h.event}</span> · {h.user ?? 'system'} ·{' '}
                                            <span className="text-slate-500">{h.at}</span>
                                            {h.note && <div className="text-slate-600">“{h.note}”</div>}
                                        </li>
                                    ))}
                                </ol>
                            </section>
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
                                <th className="hidden px-3 py-2 sm:table-cell">Mailing</th>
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
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {p.source === 'manual' ? 'added' : Math.round(p.score ?? 0)}
                                        </td>
                                        <td className="hidden px-3 py-2 text-xs sm:table-cell">
                                            {p.included === false ? (
                                                ''
                                            ) : isBlocked(h) ? (
                                                <span className="text-violet-800">Won't mail: {p.eligibility_detail}</span>
                                            ) : (
                                                'OK'
                                            )}
                                        </td>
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
