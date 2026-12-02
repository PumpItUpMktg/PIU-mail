import { Head, Link } from '@inertiajs/react';
import { useShowBrands } from '../../lib/brands';
import Layout from '../../components/Layout';

type Row = { id: string; name: string; status: string; brand: string | null; creator: string | null; homes: number; created_at: string | null };

const STATUS: Record<string, string> = { draft: 'Draft', pending_approval: 'Awaiting approval', approved: 'Approved', archived: 'Archived' };

export default function Index({ areas }: { areas: Row[] }) {
    const showBrands = useShowBrands();
    return (
        <Layout>
            <Head title="Target Areas" />
            <main className="mx-auto max-w-5xl p-4">
                <div className="mb-4 flex items-center justify-between">
                    <h1 className="text-xl font-semibold text-slate-900">Target Areas</h1>
                    <Link href="/new" className="rounded bg-slate-900 px-3 py-2 text-sm text-white">
                        New Target Area
                    </Link>
                </div>
                {areas.length === 0 ? (
                    <p className="text-slate-600">No Target Areas yet. Start one from the map.</p>
                ) : (
                    <div className="overflow-x-auto rounded border border-slate-200 bg-white">
                        <table className="w-full text-left text-sm">
                            <thead className="bg-slate-50 text-slate-600">
                                <tr>
                                    <th className="px-3 py-2">Name</th>
                                    {showBrands && <th className="px-3 py-2">Brand</th>}
                                    <th className="px-3 py-2 text-right">Homes</th>
                                    <th className="px-3 py-2">Status</th>
                                    <th className="hidden px-3 py-2 sm:table-cell">Created by</th>
                                    <th className="hidden px-3 py-2 sm:table-cell">Created</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {areas.map((a) => (
                                    <tr key={a.id} className="hover:bg-slate-50">
                                        <td className="px-3 py-2">
                                            <Link href={`/target-areas/${a.id}`} className="font-mono font-medium text-slate-900 underline-offset-2 hover:underline">
                                                {a.name}
                                            </Link>
                                        </td>
                                        {showBrands && <td className="px-3 py-2">{a.brand}</td>}
                                        <td className="px-3 py-2 text-right tabular-nums">{a.homes}</td>
                                        <td className="px-3 py-2">{STATUS[a.status] ?? a.status}</td>
                                        <td className="hidden px-3 py-2 sm:table-cell">{a.creator}</td>
                                        <td className="hidden px-3 py-2 sm:table-cell">{a.created_at}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </main>
        </Layout>
    );
}
