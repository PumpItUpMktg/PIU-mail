import { Head, Link, router, usePage } from '@inertiajs/react';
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
};
type Row = {
    status: string;
    deliverability: string | null;
    postal_city: string | null;
    lob_postcard_id: string | null;
    expected_delivery_date: string | null;
    error: string | null;
    site_address: string;
    municipality: string | null;
    site_zip: string | null;
};

const STATUS: Record<string, string> = { scheduled: 'Scheduled', sending: 'Sending to Lob', sent: 'Sent to Lob', cancelled: 'Cancelled' };
const HOME: Record<string, { label: string; cls: string }> = {
    pending: { label: 'Waiting', cls: 'text-slate-600' },
    submitted: { label: 'Sent', cls: 'text-green-700' },
    undeliverable: { label: 'Undeliverable', cls: 'text-amber-800' },
    failed: { label: 'Failed', cls: 'text-red-700' },
    cancelled: { label: 'Cancelled', cls: 'text-slate-400' },
};

export default function MailingShow({ mailing, counts, rows }: { mailing: Mailing; counts: Record<string, number>; rows: Row[] }) {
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
                            {STATUS[mailing.status] ?? mailing.status} · mail date {mailing.mail_date} · {mailing.design} ({mailing.size?.replace('x', '×')}) · {mailing.brand}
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
                {mailing.test_mode && (
                    <p className="rounded bg-amber-50 px-3 py-2 text-sm text-amber-900">TEST MODE: these postcards were rendered by Lob but never printed, mailed or billed.</p>
                )}
                {errors.mailing && <p className="text-sm text-red-700">{errors.mailing}</p>}

                <section className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                    {(['submitted', 'pending', 'undeliverable', 'failed', 'cancelled'] as const).map((k) => (
                        <div key={k} className="rounded border border-slate-200 bg-white p-3">
                            <div className={`text-2xl font-semibold ${HOME[k].cls}`}>{n(k)}</div>
                            <div className="text-xs text-slate-600">{HOME[k].label}</div>
                        </div>
                    ))}
                </section>

                <section className="overflow-x-auto rounded border border-slate-200 bg-white">
                    <table className="w-full text-left text-sm">
                        <thead className="bg-slate-50 text-slate-600">
                            <tr>
                                <th className="px-3 py-2">Address</th>
                                <th className="px-3 py-2">Status</th>
                                <th className="hidden px-3 py-2 sm:table-cell">Expected delivery</th>
                                <th className="hidden px-3 py-2 md:table-cell">Detail</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {rows.map((r, i) => (
                                <tr key={i}>
                                    <td className="px-3 py-2">
                                        {r.site_address}
                                        <div className="text-xs text-slate-500">
                                            {r.postal_city ?? r.municipality} {r.site_zip}
                                        </div>
                                    </td>
                                    <td className={`px-3 py-2 ${HOME[r.status]?.cls ?? ''}`}>{HOME[r.status]?.label ?? r.status}</td>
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
