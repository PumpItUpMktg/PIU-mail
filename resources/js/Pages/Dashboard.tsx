import { Head, Link } from '@inertiajs/react';
import { useShowBrands } from '../lib/brands';
import type { ReactNode } from 'react';
import Layout from '../components/Layout';
import { money } from '../lib/http';

type Area = { id: string; name: string; status: string; brand: string | null; creator: string | null; homes: number; when: string | null };
type Job = { id: string; number: string; address: string; job_type: string | null; tech: string | null; matched: boolean; done: string | null };
type MailingRow = { id: string; name: string; status: string; homes: number; date: string | null };
type Props = {
    isTech: boolean;
    firstName: string;
    stats: { pending: number; drafts: number; jobs: number; upcoming: number | null; postcards30: number | null; leads90: number; revenue90: number };
    areas: Area[];
    sentBack: { id: string; name: string; reason: string | null }[];
    jobs: Job[];
    mailings: MailingRow[];
};

const STATUS: Record<string, string> = { draft: 'Draft', pending_approval: 'Awaiting approval', approved: 'Approved', archived: 'Archived', scheduled: 'Scheduled', sending: 'Sending' };

function Stat({ label, value, href, tone = 'slate' }: { label: string; value: ReactNode; href?: string; tone?: 'slate' | 'amber' | 'green' }) {
    const ring = { slate: 'border-slate-200', amber: 'border-amber-300 bg-amber-50', green: 'border-green-300 bg-green-50' }[tone];
    const body = (
        <div className={`h-full rounded-lg border bg-white p-4 ${ring}`}>
            <div className="text-2xl font-semibold text-slate-900 tabular-nums">{value}</div>
            <div className="text-sm text-slate-600">{label}</div>
        </div>
    );
    return href ? (
        <Link href={href} className="block hover:opacity-90">
            {body}
        </Link>
    ) : (
        body
    );
}

function Panel({ title, action, children }: { title: string; action?: ReactNode; children: ReactNode }) {
    return (
        <section className="rounded-lg border border-slate-200 bg-white">
            <div className="flex items-center justify-between gap-3 border-b border-slate-100 px-4 py-3">
                <h2 className="font-semibold text-slate-900">{title}</h2>
                {action}
            </div>
            <div className="divide-y divide-slate-100">{children}</div>
        </section>
    );
}

const Empty = ({ children }: { children: ReactNode }) => <p className="px-4 py-6 text-sm text-slate-500">{children}</p>;

export default function Dashboard({ isTech, firstName, stats, areas, sentBack, jobs, mailings }: Props) {
    const showBrands = useShowBrands();
    return (
        <Layout>
            <Head title="Dashboard" />
            <main className="mx-auto max-w-6xl space-y-6 p-4">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold text-slate-900">Hi {firstName}</h1>
                        <p className="text-sm text-slate-600">
                            {isTech ? 'Turn a finished job into postcards for the neighbours with lookalike homes.' : "Here's what needs you and how the postcards are doing."}
                        </p>
                    </div>
                    <Link href="/new" className="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                        New Target Area
                    </Link>
                </div>

                {sentBack.length > 0 && (
                    <div className="space-y-1 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
                        <div className="font-semibold">Office sent {sentBack.length === 1 ? 'a Target Area' : `${sentBack.length} Target Areas`} back to you</div>
                        {sentBack.map((s) => (
                            <div key={s.id}>
                                <Link href={`/target-areas/${s.id}`} className="font-mono underline">
                                    {s.name}
                                </Link>
                                {s.reason && `: ${s.reason}`}
                            </div>
                        ))}
                    </div>
                )}

                <div className={`grid gap-3 ${isTech ? 'grid-cols-2 sm:grid-cols-4' : 'grid-cols-2 sm:grid-cols-3 lg:grid-cols-6'}`}>
                    <Stat label={isTech ? 'My jobs ready to target' : 'Jobs ready to target'} value={stats.jobs} href="/joby" tone={stats.jobs > 0 ? 'green' : 'slate'} />
                    <Stat label={isTech ? 'My areas awaiting approval' : 'Awaiting your approval'} value={stats.pending} href="/target-areas" tone={!isTech && stats.pending > 0 ? 'amber' : 'slate'} />
                    <Stat label={isTech ? 'My drafts' : 'Drafts'} value={stats.drafts} href="/target-areas" />
                    {!isTech && <Stat label="Mailings scheduled" value={stats.upcoming ?? 0} />}
                    {!isTech && <Stat label="Postcards sent (30 days)" value={stats.postcards30 ?? 0} />}
                    <Stat
                        label={`Leads from postcards (90 days)${stats.revenue90 > 0 ? ` · ${money(stats.revenue90)} paid` : ''}`}
                        value={stats.leads90}
                        href="/joby?tab=postcards"
                    />
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Panel title={isTech ? 'My jobs ready to target' : 'Jobs ready to target'} action={<Link href="/joby" className="shrink-0 text-sm underline">All jobs</Link>}>
                        {jobs.length === 0 ? (
                            <Empty>No finished jobs waiting. New ones arrive from Joby every 10 minutes.</Empty>
                        ) : (
                            jobs.map((j) => (
                                <div key={j.id} className="flex items-center gap-3 px-4 py-3 text-sm">
                                    <div className="min-w-0 flex-1">
                                        <div className="truncate text-slate-900">{j.address}</div>
                                        <div className="text-xs text-slate-500">
                                            #{j.number}
                                            {j.job_type && ` · ${j.job_type}`}
                                            {j.tech && ` · tech ${j.tech}`}
                                            {j.done && ` · done ${j.done}`}
                                        </div>
                                    </div>
                                    <Link href={j.matched ? `/new?joby=${j.id}` : '/new'} className="shrink-0 rounded bg-slate-900 px-3 py-1.5 text-xs text-white">
                                        Create Target Area
                                    </Link>
                                </div>
                            ))
                        )}
                    </Panel>

                    <Panel title={isTech ? 'My Target Areas in progress' : 'Waiting for your approval'} action={<Link href="/target-areas" className="shrink-0 text-sm underline">All Target Areas</Link>}>
                        {areas.length === 0 ? (
                            <Empty>{isTech ? 'Nothing in progress. Start one from a finished job.' : 'Nothing to approve right now.'}</Empty>
                        ) : (
                            areas.map((a) => (
                                <Link key={a.id} href={`/target-areas/${a.id}`} className="flex items-center gap-3 px-4 py-3 text-sm hover:bg-slate-50">
                                    <div className="min-w-0 flex-1">
                                        <div className="truncate font-mono text-slate-900">{a.name}</div>
                                        <div className="text-xs text-slate-500">
                                            {a.homes} homes{showBrands && a.brand && ` · ${a.brand}`}
                                            {!isTech && a.creator && ` · by ${a.creator}`}
                                            {a.when && ` · ${a.when}`}
                                        </div>
                                    </div>
                                    <span className="shrink-0 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-700">{STATUS[a.status] ?? a.status}</span>
                                </Link>
                            ))
                        )}
                    </Panel>

                    {!isTech && (
                        <Panel title="Mailings scheduled">
                            {mailings.length === 0 ? (
                                <Empty>No mailings waiting to go out.</Empty>
                            ) : (
                                mailings.map((m) => (
                                    <Link key={m.id} href={`/mailings/${m.id}`} className="flex items-center gap-3 px-4 py-3 text-sm hover:bg-slate-50">
                                        <div className="min-w-0 flex-1">
                                            <div className="truncate font-mono text-slate-900">{m.name}</div>
                                            <div className="text-xs text-slate-500">
                                                {m.homes} postcards{m.date && ` · mail date ${m.date}`}
                                            </div>
                                        </div>
                                        <span className="shrink-0 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-700">{STATUS[m.status] ?? m.status}</span>
                                    </Link>
                                ))
                            )}
                        </Panel>
                    )}
                </div>
            </main>
        </Layout>
    );
}
