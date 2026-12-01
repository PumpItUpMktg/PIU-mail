import { Head, Link, router } from '@inertiajs/react';
import Layout from '../../components/Layout';

type InboxRow = { id: string; number: string; address: string; job_type: string | null; brand: string | null; done_at: string | null; matched: boolean };
type PostcardRow = {
    id: string;
    number: string;
    address: string;
    job_type: string | null;
    status: string | null;
    created_at: string | null;
    mailing: { id: string; name: string } | null;
    how: string;
    invoiced: number | null;
    revenue: number | null;
};
type Props = {
    tab: 'inbox' | 'postcards';
    inbox: InboxRow[];
    postcards: PostcardRow[];
    totals: { leads: number; revenue: number };
    connected: boolean | null;
    lastSync: string | null;
    lastError: string | null;
};

const usd = (n: number | null) => (n == null ? '—' : `$${n.toFixed(2)}`);

export default function JobyIndex({ tab, inbox, postcards, totals, connected, lastSync, lastError }: Props) {
    const tabLink = (t: Props['tab'], label: string) => (
        <Link href={`/joby?tab=${t}`} preserveScroll className={`px-4 py-2 text-sm ${tab === t ? 'border-b-2 border-slate-900 font-medium' : 'text-slate-500'}`}>
            {label}
        </Link>
    );

    return (
        <Layout>
            <Head title="Joby jobs" />
            <main className="mx-auto max-w-6xl space-y-4 p-4">
                <div className="flex flex-wrap items-end justify-between gap-2">
                    <div>
                        <h1 className="text-xl font-semibold text-slate-900">Joby jobs</h1>
                        <p className="text-sm text-slate-600">Finished jobs become Target Areas in one click; new leads from mailed homes show up as postcard results.</p>
                    </div>
                    <p className="text-xs text-slate-500">
                        {connected === false ? 'Joby is not connected (admin > Tenants).' : lastSync ? `Synced from Joby ${lastSync} (every 10 minutes)` : 'Waiting for the first Joby sync'}
                    </p>
                </div>
                {lastError && <p className="rounded bg-red-50 px-3 py-2 text-sm text-red-800">Last Joby sync failed: {lastError}</p>}

                <div className="flex border-b border-slate-200">
                    {tabLink('inbox', `Ready to target (${inbox.length})`)}
                    {tabLink('postcards', `From postcards (${totals.leads})`)}
                </div>

                {tab === 'inbox' ? (
                    <div className="overflow-x-auto rounded border border-slate-200 bg-white">
                        <table className="w-full text-left text-sm">
                            <thead className="bg-slate-50 text-slate-600">
                                <tr>
                                    <th className="px-3 py-2">Job</th>
                                    <th className="px-3 py-2">Address</th>
                                    <th className="hidden px-3 py-2 md:table-cell">Service</th>
                                    <th className="hidden px-3 py-2 sm:table-cell">Done</th>
                                    <th className="px-3 py-2"></th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {inbox.length === 0 && (
                                    <tr>
                                        <td colSpan={5} className="px-3 py-6 text-center text-slate-500">
                                            No finished New Jersey jobs waiting. Jobs marked Done in Joby appear here.
                                        </td>
                                    </tr>
                                )}
                                {inbox.map((j) => (
                                    <tr key={j.id}>
                                        <td className="px-3 py-2 font-mono text-xs">#{j.number}</td>
                                        <td className="px-3 py-2">
                                            {j.address}
                                            {!j.matched && <div className="text-xs text-amber-700">Home not found in the parcel data: pick it on the map</div>}
                                        </td>
                                        <td className="hidden px-3 py-2 md:table-cell">
                                            {j.job_type}
                                            {j.brand && <div className="text-xs text-slate-500">{j.brand}</div>}
                                        </td>
                                        <td className="hidden px-3 py-2 sm:table-cell">{j.done_at}</td>
                                        <td className="space-x-3 px-3 py-2 text-right whitespace-nowrap">
                                            <Link href={j.matched ? `/?joby=${j.id}` : '/'} className="rounded bg-slate-900 px-3 py-1.5 text-xs text-white">
                                                Create Target Area
                                            </Link>
                                            <button onClick={() => router.post(`/joby/${j.id}/dismiss`, {}, { preserveScroll: true })} className="text-xs text-slate-500 underline">
                                                Hide
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <>
                        <p className="text-sm text-slate-700">
                            <span className="font-semibold">{totals.leads}</span> leads from postcards · <span className="font-semibold">{usd(totals.revenue)}</span> paid so far
                        </p>
                        <div className="overflow-x-auto rounded border border-slate-200 bg-white">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-slate-50 text-slate-600">
                                    <tr>
                                        <th className="px-3 py-2">Lead</th>
                                        <th className="px-3 py-2">Address</th>
                                        <th className="hidden px-3 py-2 md:table-cell">Mailing</th>
                                        <th className="hidden px-3 py-2 sm:table-cell">Status</th>
                                        <th className="px-3 py-2 text-right">Paid</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {postcards.length === 0 && (
                                        <tr>
                                            <td colSpan={5} className="px-3 py-6 text-center text-slate-500">
                                                No leads from postcards yet. A new Joby lead at a home you mailed in the last 180 days shows here.
                                            </td>
                                        </tr>
                                    )}
                                    {postcards.map((p) => (
                                        <tr key={p.id}>
                                            <td className="px-3 py-2">
                                                <span className="font-mono text-xs">#{p.number}</span>
                                                <div className="text-xs text-slate-500">{p.created_at}</div>
                                            </td>
                                            <td className="px-3 py-2">
                                                {p.address}
                                                <div className="text-xs text-slate-500">
                                                    {p.job_type} · {p.how}
                                                </div>
                                            </td>
                                            <td className="hidden px-3 py-2 md:table-cell">
                                                {p.mailing ? (
                                                    <Link href={`/mailings/${p.mailing.id}`} className="font-mono text-xs underline">
                                                        {p.mailing.name}
                                                    </Link>
                                                ) : (
                                                    <span className="text-xs text-slate-500">—</span>
                                                )}
                                            </td>
                                            <td className="hidden px-3 py-2 sm:table-cell">{p.status}</td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {usd(p.revenue)}
                                                {p.invoiced ? <div className="text-xs text-slate-500">of {usd(p.invoiced)}</div> : null}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}
            </main>
        </Layout>
    );
}
