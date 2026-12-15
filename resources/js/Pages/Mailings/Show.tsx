import { Head, Link, router, usePage } from '@inertiajs/react';
import { useShowBrands } from '../../lib/brands';
import { useEffect } from 'react';
import Layout from '../../components/Layout';

type Mailing = {
    id: string;
    name: string;
    status: string;
    test_mode: boolean;
    mail_date: string | null;
    size: string | null;
    design: string | null;
    brand: string | null;
    estimated_cost: number | null;
    area: { id: string; name: string };
    can_cancel: boolean;
    live: boolean;
};
type Row = {
    status: string;
    addressee: string | null;
    deliverability: string | null;
    postal_city: string | null;
    lob_postcard_id: string | null;
    expected_delivery_date: string | null;
    error: string | null;
    tracking_status: string | null;
    tracking_at: string | null;
    site_address: string;
    municipality: string | null;
    site_zip: string | null;
};

const STATUS: Record<string, string> = { scheduled: 'Scheduled', sending: 'Sending to Lob', sent: 'Sent to Lob', cancelled: 'Cancelled' };
const HOME: Record<string, { label: string; cls: string }> = {
    pending: { label: 'Waiting', cls: 'text-slate-600' },
    submitted: { label: 'Sent', cls: 'text-green-700' },
    undeliverable: { label: 'Undeliverable', cls: 'text-amber-800' },
    no_door_delivery: { label: 'Held: no door delivery', cls: 'text-amber-800' },
    failed: { label: 'Failed', cls: 'text-red-700' },
    cancelled: { label: 'Cancelled', cls: 'text-slate-400' },
};

type Results = { leads: number; done: number; invoiced: number; revenue: number; follow_ups: number; follow_up_revenue: number };
type PushSummary = {
    added?: number;
    linked?: number;
    already?: number;
    customer?: number;
    no_name?: number;
    not_approved?: number;
    no_contact?: number;
    failed?: number;
    custom_fields_kept?: boolean | null;
    error?: string | null;
};
type Joby = { can_push: boolean; started_at: string | null; finished_at: string | null; summary: PushSummary | null; named: number };
type Props = {
    mailing: Mailing;
    counts: Record<string, number>;
    tracking: Record<string, number>;
    trackingLabels: Record<string, string>;
    rows: Row[];
    results: Results;
    joby: Joby;
};

export default function MailingShow({ mailing, counts, tracking, trackingLabels, rows, results, joby }: Props) {
    const showBrands = useShowBrands();
    // While the mailing is going to Lob, refresh every 5 seconds; stops by itself when done.
    useEffect(() => {
        if (!mailing.live) return;
        const t = window.setInterval(() => router.reload({ only: ['mailing', 'counts', 'tracking', 'rows'] }), 5000);
        return () => window.clearInterval(t);
    }, [mailing.live]);
    // While the Joby push runs, refresh every 5 seconds until it reports.
    const pushing = joby.started_at !== null && joby.finished_at === null;
    useEffect(() => {
        if (!pushing) return;
        const t = window.setInterval(() => router.reload({ only: ['joby', 'results'] }), 5000);
        return () => window.clearInterval(t);
    }, [pushing]);
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const n = (k: string) => counts[k] ?? 0;

    return (
        <Layout>
            <Head title={mailing.name} />
            <main className="mx-auto max-w-5xl space-y-4 p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="font-mono text-xl font-semibold break-all text-slate-900">{mailing.name}</h1>
                        <p className="text-sm text-slate-600">
                            {STATUS[mailing.status] ?? mailing.status} · mail date {mailing.mail_date} · {mailing.design} ({mailing.size?.replace('x', '×')}){showBrands && ` · ${mailing.brand}`}
                        </p>
                        <p className="text-sm text-slate-600">
                            Target Area{' '}
                            <Link href={`/target-areas/${mailing.area.id}`} className="font-mono underline">
                                {mailing.area.name}
                            </Link>
                            {mailing.estimated_cost != null && ` · estimated postcards $${mailing.estimated_cost.toFixed(2)}`}
                        </p>
                    </div>
                    {mailing.can_cancel && (
                        <button
                            onClick={() => confirm(`Cancel ${mailing.name}? Its homes can be mailed again.`) && router.post(`/mailings/${mailing.id}/cancel`)}
                            className="rounded border border-red-300 bg-white px-3 py-2 text-sm text-red-700"
                        >
                            Cancel mailing
                        </button>
                    )}
                </div>
                {mailing.live && (
                    <p className="flex items-center gap-2 rounded bg-sky-50 px-3 py-2 text-sm text-sky-900">
                        <span className="inline-block h-2 w-2 animate-pulse rounded-full bg-sky-500" />
                        Sending to Lob: this page updates by itself.
                    </p>
                )}
                {mailing.test_mode && (
                    <p className="rounded bg-amber-50 px-3 py-2 text-sm text-amber-900">TEST MODE: Lob renders these postcards but never prints, mails or bills them.</p>
                )}
                {errors.mailing && <p className="text-sm text-red-700">{errors.mailing}</p>}

                <section className="grid grid-cols-2 gap-2 sm:grid-cols-6">
                    {(['submitted', 'pending', 'undeliverable', 'no_door_delivery', 'failed', 'cancelled'] as const).map((k) => (
                        <div key={k} className="rounded border border-slate-200 bg-white p-3">
                            <div className={`text-2xl font-semibold ${HOME[k].cls}`}>{n(k)}</div>
                            <div className="text-xs text-slate-600">{HOME[k].label}</div>
                        </div>
                    ))}
                </section>

                {n('submitted') > 0 && (
                    <section className="rounded border border-slate-200 bg-white p-3 text-sm">
                        <h2 className="mb-1 font-medium text-slate-900">Results (from Joby)</h2>
                        {results.leads === 0 ? (
                            <p className="text-slate-500">No Joby leads from these homes yet. A new lead at a mailed address within 180 days counts here.</p>
                        ) : (
                            <div className="flex flex-wrap gap-x-6 gap-y-1">
                                <span>
                                    <span className="font-semibold">{results.leads}</span> leads ({results.done} done)
                                </span>
                                <span>
                                    <span className="font-semibold">${results.revenue.toFixed(2)}</span> paid of ${results.invoiced.toFixed(2)} invoiced
                                </span>
                                {mailing.estimated_cost != null && mailing.estimated_cost > 0 && (
                                    <span>
                                        vs postcards ${mailing.estimated_cost.toFixed(2)}:{' '}
                                        <span className="font-semibold">{(results.revenue / mailing.estimated_cost).toFixed(1)}×</span> return
                                    </span>
                                )}
                            </div>
                        )}
                        {results.follow_ups > 0 && (
                            <p className="mt-1 text-slate-600">
                                Plus <span className="font-semibold">{results.follow_ups}</span> neighbor follow-up leads you added to Joby
                                {results.follow_up_revenue > 0 && <> (${results.follow_up_revenue.toFixed(2)} paid)</>}. These don't count as postcard responses.
                            </p>
                        )}
                    </section>
                )}

                {!mailing.test_mode && n('submitted') > 0 && <JobyPanel mailing={mailing} joby={joby} pushing={pushing} error={errors.joby} />}

                {n('submitted') > 0 && (
                    <section className="rounded border border-slate-200 bg-white p-3 text-sm">
                        <h2 className="mb-1 font-medium text-slate-900">USPS tracking (from Lob)</h2>
                        {Object.keys(tracking).length === 0 ? (
                            <p className="text-slate-500">No tracking yet. Lob reports "mailed" once the cards enter the mail, usually within a few business days.</p>
                        ) : (
                            <div className="flex flex-wrap gap-x-4 gap-y-1">
                                {Object.entries(trackingLabels).map(([k, label]) =>
                                    tracking[k] ? (
                                        <span key={k} className={k === 'returned_to_sender' ? 'text-amber-800' : 'text-slate-700'}>
                                            <span className="font-semibold">{tracking[k]}</span> {label.toLowerCase()}
                                        </span>
                                    ) : null,
                                )}
                            </div>
                        )}
                        {(tracking.returned_to_sender ?? 0) > 0 && (
                            <p className="mt-1 text-xs text-amber-800">Returned homes were added to the do-not-mail list for a year (reason: returned mail).</p>
                        )}
                    </section>
                )}

                <section className="overflow-x-auto rounded border border-slate-200 bg-white">
                    <table className="w-full text-left text-sm">
                        <thead className="bg-slate-50 text-slate-600">
                            <tr>
                                <th className="px-3 py-2">Address</th>
                                <th className="px-3 py-2">Status</th>
                                <th className="px-3 py-2">Tracking</th>
                                <th className="hidden px-3 py-2 sm:table-cell">Expected delivery</th>
                                <th className="hidden px-3 py-2 md:table-cell">Detail</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {rows.map((r, i) => (
                                <tr key={i}>
                                    <td className="px-3 py-2">
                                        {r.addressee && r.addressee !== 'Current Resident' && <div className="text-xs text-slate-700">{r.addressee}</div>}
                                        {r.site_address}
                                        <div className="text-xs text-slate-500">
                                            {r.postal_city ?? r.municipality} {r.site_zip}
                                        </div>
                                    </td>
                                    <td className={`px-3 py-2 ${HOME[r.status]?.cls ?? ''}`}>{HOME[r.status]?.label ?? r.status}</td>
                                    <td className={`px-3 py-2 ${r.tracking_status === 'returned_to_sender' ? 'text-amber-800' : ''}`}>
                                        {r.tracking_status ? trackingLabels[r.tracking_status] ?? r.tracking_status : ''}
                                    </td>
                                    <td className="hidden px-3 py-2 sm:table-cell">{r.expected_delivery_date ?? ''}</td>
                                    <td className="hidden px-3 py-2 text-xs text-slate-600 md:table-cell">{r.error ?? r.lob_postcard_id ?? ''}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </section>
            </main>
        </Layout>
    );
}

function JobyPanel({ mailing, joby, pushing, error }: { mailing: Mailing; joby: Joby; pushing: boolean; error?: string }) {
    const s = joby.summary;
    const parts = s
        ? ([
              ['added', 'added as new leads'],
              ['linked', 'matched to an existing Joby client'],
              ['already', 'were already in Joby from PIU-mail'],
              ['customer', 'skipped: already your customers'],
              ['no_name', 'skipped: no owner name'],
              ['not_approved', 'skipped: owner name not approved'],
              ['no_contact', 'skipped: no phone or email'],
              ['failed', 'failed'],
          ] as const).filter(([k]) => (s[k] ?? 0) > 0)
        : [];

    return (
        <section className="space-y-2 rounded border border-slate-200 bg-white p-3 text-sm">
            <h2 className="font-medium text-slate-900">Neighbor follow-up in Joby</h2>
            {joby.started_at === null ? (
                <>
                    <p className="text-slate-700">
                        Adds each mailed home with an owner name and a phone or email to Joby as a lead, with its mailer fields: this mailing, the technician, the original customer, the mail date and the product.
                        {joby.named === 0 && ' No home in this mailing has an owner name yet.'}
                    </p>
                    {joby.can_push && (
                        <button
                            onClick={() => confirm(`Add the mailed neighbors of ${mailing.name} to Joby as leads? This runs once.`) && router.post(`/mailings/${mailing.id}/joby`, {}, { preserveScroll: true })}
                            className="rounded bg-slate-900 px-3 py-1.5 text-white"
                        >
                            Add to Joby
                        </button>
                    )}
                </>
            ) : pushing ? (
                <p className="flex items-center gap-2 text-sky-900">
                    <span className="inline-block h-2 w-2 animate-pulse rounded-full bg-sky-500" />
                    Adding to Joby (started {joby.started_at}). This page updates by itself.
                </p>
            ) : (
                <>
                    <p className="text-slate-700">Added to Joby {joby.finished_at}.</p>
                    {parts.length > 0 && (
                        <ul className="space-y-0.5">
                            {parts.map(([k, label]) => (
                                <li key={k} className={k === 'failed' ? 'text-red-700' : 'text-slate-700'}>
                                    <span className="font-semibold">{s?.[k]}</span> {label}
                                </li>
                            ))}
                        </ul>
                    )}
                    {s?.custom_fields_kept === false && (
                        <p className="text-amber-800">Joby didn't keep the mailer fields. Check their keys in Joby; the same details are in each lead's internal note.</p>
                    )}
                    {s?.error && <p className="text-red-700">{s.error}</p>}
                </>
            )}
            {error && <p className="text-red-700">{error}</p>}
        </section>
    );
}
