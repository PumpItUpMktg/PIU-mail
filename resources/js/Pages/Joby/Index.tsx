import { Head, Link, router } from '@inertiajs/react';
import { useShowBrands } from '../../lib/brands';
import { useState, type FormEvent } from 'react';
import Layout from '../../components/Layout';

type InboxRow = { id: string; number: string; address: string; job_type: string | null; tech: string | null; brand: string | null; done_at: string | null; matched: boolean; name_check: string | null };
type PostcardRow = {
    id: string;
    number: string;
    address: string;
    job_type: string | null;
    tech: string | null;
    status: string | null;
    created_at: string | null;
    mailing: { id: string; name: string } | null;
    how: string;
    invoiced: number | null;
    revenue: number | null;
};
type AllRow = {
    id: string;
    number: string;
    address: string;
    status: string | null;
    job_type: string | null;
    tech: string | null;
    brand: string | null;
    updated: string | null;
    in_area: boolean;
    matched: boolean;
    name_check: string | null;
    target_area_id: string | null;
    hidden: boolean;
    mailing: { id: string; name: string } | null;
    can_target: boolean;
};
type Paginated<T> = { data: T[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
type Props = {
    tab: 'inbox' | 'postcards' | 'all';
    all: Paginated<AllRow> | null;
    filters: { q: string; status: string };
    statuses: string[];
    counts: { all: number };
    inbox: InboxRow[];
    postcards: PostcardRow[];
    totals: { leads: number; revenue: number };
    connected: boolean | null;
    techUnlinked: boolean;
    lastSync: string | null;
    lastError: string | null;
};

const usd = (n: number | null) => (n == null ? '—' : `$${n.toFixed(2)}`);

export default function JobyIndex({ tab, inbox, postcards, totals, connected, lastSync, lastError, all, filters, statuses, counts, techUnlinked }: Props) {
    const showBrands = useShowBrands();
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
                {techUnlinked && (
                    <p className="rounded bg-amber-50 px-3 py-2 text-sm text-amber-900">Your login isn't linked to your Joby field worker yet, so no jobs show. Ask Office to link it on the Team page.</p>
                )}

                <div className="flex border-b border-slate-200">
                    {tabLink('inbox', `Ready to target (${inbox.length})`)}
                    {tabLink('postcards', `From postcards (${totals.leads})`)}
                    {tabLink('all', `All jobs (${counts.all})`)}
                </div>

                {tab === 'all' && all ? (
                    <AllJobs all={all} filters={filters} statuses={statuses} />
                ) : tab === 'inbox' ? (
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
                                            No finished jobs waiting in New Jersey or eastern Pennsylvania. Jobs marked Done in Joby appear here.
                                        </td>
                                    </tr>
                                )}
                                {inbox.map((j) => (
                                    <tr key={j.id}>
                                        <td className="px-3 py-2 font-mono text-xs">#{j.number}</td>
                                        <td className="px-3 py-2">
                                            {j.address}
                                            {!j.matched && <div className="text-xs text-amber-700">Home not found in the parcel data: pick it on the map</div>}
                                            <NameBadge check={j.name_check} />
                                        </td>
                                        <td className="hidden px-3 py-2 md:table-cell">
                                            {j.job_type}
                                            {j.tech && <div className="text-xs text-slate-600">Tech: {j.tech}</div>}
                                            {showBrands && j.brand && <div className="text-xs text-slate-500">{j.brand}</div>}
                                        </td>
                                        <td className="hidden px-3 py-2 sm:table-cell">{j.done_at}</td>
                                        <td className="space-x-3 px-3 py-2 text-right whitespace-nowrap">
                                            <Link href={j.matched ? `/new?joby=${j.id}` : '/new'} className="rounded bg-slate-900 px-3 py-1.5 text-xs text-white">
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
                                                    {p.job_type}
                                                    {p.tech ? ` · tech ${p.tech}` : ''} · {p.how}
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

function AllJobs({ all, filters, statuses }: { all: Paginated<AllRow>; filters: Props['filters']; statuses: string[] }) {
    const showBrands = useShowBrands();
    const [q, setQ] = useState(filters.q);
    const search = (e: FormEvent) => {
        e.preventDefault();
        router.get('/joby', { tab: 'all', q, status: filters.status }, { preserveState: true });
    };

    return (
        <section className="space-y-2">
            <div className="flex flex-wrap gap-2">
                <form onSubmit={search} className="flex min-w-0 flex-1 gap-2">
                    <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Address, town, ZIP, job # or service" className="min-w-0 flex-1 rounded border border-slate-300 px-3 py-2 text-sm" />
                    <button className="rounded border border-slate-300 bg-white px-3 text-sm">Search</button>
                </form>
                <select
                    value={filters.status}
                    onChange={(e) => router.get('/joby', { tab: 'all', q: filters.q, status: e.target.value }, { preserveState: true })}
                    className="rounded border border-slate-300 px-2 py-2 text-sm"
                >
                    <option value="">All statuses</option>
                    {statuses.map((s) => (
                        <option key={s} value={s}>
                            {s}
                        </option>
                    ))}
                </select>
            </div>
            <p className="text-xs text-slate-500">{all.total} jobs · names, phones and emails are never copied from Joby</p>
            <div className="overflow-x-auto rounded border border-slate-200 bg-white">
                <table className="w-full text-left text-sm">
                    <thead className="bg-slate-50 text-slate-600">
                        <tr>
                            <th className="px-3 py-2">Job</th>
                            <th className="px-3 py-2">Address</th>
                            <th className="hidden px-3 py-2 md:table-cell">Service</th>
                            <th className="px-3 py-2">Status</th>
                            <th className="hidden px-3 py-2 sm:table-cell">Updated</th>
                            <th className="px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {all.data.length === 0 && (
                            <tr>
                                <td colSpan={6} className="px-3 py-6 text-center text-slate-500">
                                    No jobs match.
                                </td>
                            </tr>
                        )}
                        {all.data.map((j) => (
                            <tr key={j.id} className={j.hidden ? 'text-slate-400' : ''}>
                                <td className="px-3 py-2 font-mono text-xs">#{j.number}</td>
                                <td className="px-3 py-2">
                                    {j.address}
                                    {!j.in_area && <div className="text-xs text-slate-500">Outside our area</div>}
                                    {j.in_area && !j.matched && <div className="text-xs text-amber-700">Home not found in the parcel data</div>}
                                    <NameBadge check={j.name_check} />
                                </td>
                                <td className="hidden px-3 py-2 md:table-cell">
                                    {j.job_type}
                                    {j.tech && <div className="text-xs text-slate-600">Tech: {j.tech}</div>}
                                    {showBrands && j.brand && <div className="text-xs text-slate-500">{j.brand}</div>}
                                </td>
                                <td className="px-3 py-2">
                                    {j.status}
                                    {j.mailing && (
                                        <div className="text-xs">
                                            From{' '}
                                            <Link href={`/mailings/${j.mailing.id}`} className="font-mono underline">
                                                {j.mailing.name}
                                            </Link>
                                        </div>
                                    )}
                                </td>
                                <td className="hidden px-3 py-2 sm:table-cell">{j.updated}</td>
                                <td className="space-x-3 px-3 py-2 text-right text-xs whitespace-nowrap">
                                    {j.target_area_id ? (
                                        <Link href={`/target-areas/${j.target_area_id}`} className="underline">
                                            Target Area
                                        </Link>
                                    ) : j.can_target && !j.hidden ? (
                                        <Link href={j.matched ? `/new?joby=${j.id}` : '/new'} className="rounded bg-slate-900 px-2 py-1 text-white">
                                            Create Target Area
                                        </Link>
                                    ) : null}
                                    {j.hidden && (
                                        <button onClick={() => router.post(`/joby/${j.id}/unhide`, {}, { preserveScroll: true })} className="underline">
                                            Unhide
                                        </button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {all.links.length > 3 && (
                <nav className="flex flex-wrap gap-1 text-sm">
                    {all.links.map((l, i) =>
                        l.url ? (
                            <Link key={i} href={l.url} preserveScroll className={`rounded px-2 py-1 ${l.active ? 'bg-slate-900 text-white' : 'bg-white'}`}>
                                <span dangerouslySetInnerHTML={{ __html: l.label }} />
                            </Link>
                        ) : (
                            <span key={i} className="px-2 py-1 text-slate-400" dangerouslySetInnerHTML={{ __html: l.label }} />
                        ),
                    )}
                </nav>
            )}
        </section>
    );
}

/** Does the Joby client's name match the home's owner (from Tracerfy)? A flag to look at, not a block. */
const NAME_BADGE: Record<string, { label: string; cls: string }> = {
    match: { label: 'Owner', cls: 'bg-green-100 text-green-800' },
    last_name: { label: 'Same last name as owner', cls: 'bg-sky-100 text-sky-800' },
    different: { label: 'Not the owner: maybe a tenant or the wrong home', cls: 'bg-amber-100 text-amber-900' },
};

function NameBadge({ check }: { check: string | null }) {
    const b = check ? NAME_BADGE[check] : undefined;
    if (!b) return null;
    return <div className={`mt-0.5 inline-block rounded px-1.5 py-0.5 text-xs ${b.cls}`}>{b.label}</div>;
}
