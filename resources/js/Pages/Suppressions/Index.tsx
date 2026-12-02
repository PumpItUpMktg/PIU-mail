import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import Layout from '../../components/Layout';
import { useShowBrands } from '../../lib/brands';

type Row = {
    id: string;
    address: string;
    brand: string;
    reason: string;
    note: string | null;
    expires_on: string | null;
    expired: boolean;
    matched: boolean;
    source: string;
    added_by: string | null;
    added_on: string | null;
    can_delete: boolean;
};
type Paginated<T> = { data: T[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
type Props = {
    rows: Paginated<Row>;
    q: string;
    reasons: Record<string, string>;
    brands: { id: string; name: string }[];
    needsCompany: boolean;
    companies: { id: string; name: string }[];
};

export default function Suppressions({ rows, q, reasons, brands, needsCompany, companies }: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const showBrands = useShowBrands();
    const [search, setSearch] = useState(q);
    const add = useForm({ street: '', zip: '', reason: 'do_not_mail', brand_id: '', note: '', expires_on: '', tenant_id: companies[0]?.id ?? '' });
    const upload = useForm<{ file: File | null; brand_id: string; tenant_id: string }>({ file: null, brand_id: '', tenant_id: companies[0]?.id ?? '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        add.post('/suppressions', { preserveScroll: true, onSuccess: () => add.reset('street', 'note', 'expires_on') });
    };
    const importCsv = (e: FormEvent) => {
        e.preventDefault();
        upload.post('/suppressions/import', { preserveScroll: true, forceFormData: true, onSuccess: () => upload.reset('file') });
    };

    const input = 'w-full rounded border border-slate-300 px-3 py-2 text-sm';
    const companyPicker = (value: string, set: (v: string) => void) =>
        needsCompany && (
            <label className="block text-sm">
                <span className="text-slate-700">Company</span>
                <select value={value} onChange={(e) => set(e.target.value)} className={`mt-1 ${input}`}>
                    {companies.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </select>
            </label>
        );
    const brandPicker = (value: string, set: (v: string) => void) =>
        brands.length > 1 && (
        <label className="block text-sm">
            <span className="text-slate-700">Applies to</span>
            <select value={value} onChange={(e) => set(e.target.value)} className={`mt-1 ${input}`}>
                <option value="">All brands</option>
                {brands.map((b) => (
                    <option key={b.id} value={b.id}>
                        {b.name} only
                    </option>
                ))}
            </select>
        </label>
    );

    return (
        <Layout>
            <Head title="Do not mail" />
            <main className="mx-auto max-w-6xl space-y-4 p-4">
                <div>
                    <h1 className="text-xl font-semibold text-slate-900">Do-not-mail list</h1>
                    <p className="text-sm text-slate-600">Homes your company never mails{showBrands ? ', for every brand unless limited to one' : ''}. Anyone can add; Office can remove.</p>
                </div>

                <div className="grid gap-4 md:grid-cols-2">
                    <form onSubmit={submit} className="space-y-3 rounded border border-slate-200 bg-white p-4">
                        <h2 className="font-medium text-slate-900">Add an address</h2>
                        {companyPicker(add.data.tenant_id, (v) => add.setData('tenant_id', v))}
                        <div className="flex gap-2">
                            <input value={add.data.street} onChange={(e) => add.setData('street', e.target.value)} placeholder="12 Main St" className={input} required />
                            <input
                                value={add.data.zip}
                                onChange={(e) => add.setData('zip', e.target.value)}
                                placeholder="ZIP"
                                inputMode="numeric"
                                maxLength={5}
                                className="w-24 rounded border border-slate-300 px-3 py-2 text-sm"
                                required
                            />
                        </div>
                        {(add.errors.street || add.errors.zip) && <p className="text-sm text-red-700">{add.errors.street ?? add.errors.zip}</p>}
                        <div className="grid grid-cols-2 gap-2">
                            <label className="block text-sm">
                                <span className="text-slate-700">Reason</span>
                                <select value={add.data.reason} onChange={(e) => add.setData('reason', e.target.value)} className={`mt-1 ${input}`}>
                                    {Object.entries(reasons).map(([v, l]) => (
                                        <option key={v} value={v}>
                                            {l}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            {brandPicker(add.data.brand_id, (v) => add.setData('brand_id', v))}
                        </div>
                        <input value={add.data.note} onChange={(e) => add.setData('note', e.target.value)} placeholder="Note (optional)" maxLength={500} className={input} />
                        <label className="block text-sm">
                            <span className="text-slate-700">Expires (optional)</span>
                            <input type="date" value={add.data.expires_on} onChange={(e) => add.setData('expires_on', e.target.value)} className={`mt-1 ${input}`} />
                        </label>
                        {add.errors.expires_on && <p className="text-sm text-red-700">{add.errors.expires_on}</p>}
                        <button disabled={add.processing} className="rounded bg-slate-900 px-4 py-2 text-sm text-white disabled:opacity-50">
                            Add to do-not-mail list
                        </button>
                    </form>

                    <form onSubmit={importCsv} className="space-y-3 rounded border border-slate-200 bg-white p-4">
                        <h2 className="font-medium text-slate-900">Import a CSV</h2>
                        <p className="text-sm text-slate-600">
                            Columns: <code>address</code>, <code>zip</code>, and optionally <code>reason</code> ({Object.keys(reasons).join(', ')}; default do_not_mail) and <code>note</code>.
                        </p>
                        {companyPicker(upload.data.tenant_id, (v) => upload.setData('tenant_id', v))}
                        <input type="file" accept=".csv,text/csv" onChange={(e) => upload.setData('file', e.target.files?.[0] ?? null)} className="block text-sm" required />
                        {brandPicker(upload.data.brand_id, (v) => upload.setData('brand_id', v))}
                        {(upload.errors.file || errors.file) && <p className="text-sm text-red-700">{upload.errors.file ?? errors.file}</p>}
                        <button disabled={upload.processing || !upload.data.file} className="rounded bg-slate-900 px-4 py-2 text-sm text-white disabled:opacity-50">
                            Import
                        </button>
                    </form>
                </div>

                <section className="space-y-2">
                    <form
                        onSubmit={(e) => (e.preventDefault(), router.get('/suppressions', { q: search }, { preserveState: true }))}
                        className="flex max-w-md gap-2"
                    >
                        <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search addresses" className={input} />
                        <button className="rounded border border-slate-300 bg-white px-3 text-sm">Search</button>
                    </form>
                    <div className="overflow-x-auto rounded border border-slate-200 bg-white">
                        <table className="w-full text-left text-sm">
                            <thead className="bg-slate-50 text-slate-600">
                                <tr>
                                    <th className="px-3 py-2">Address</th>
                                    <th className="px-3 py-2">Reason</th>
                                    {showBrands && <th className="hidden px-3 py-2 md:table-cell">Applies to</th>}
                                    <th className="hidden px-3 py-2 md:table-cell">Added</th>
                                    <th className="px-3 py-2"></th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {rows.data.length === 0 && (
                                    <tr>
                                        <td colSpan={5} className="px-3 py-6 text-center text-slate-500">
                                            No addresses yet.
                                        </td>
                                    </tr>
                                )}
                                {rows.data.map((r) => (
                                    <tr key={r.id} className={r.expired ? 'text-slate-400' : ''}>
                                        <td className="px-3 py-2">
                                            {r.address}
                                            {!r.matched && <div className="text-xs text-amber-700">Not matched to a parcel: blocked by street + ZIP</div>}
                                        </td>
                                        <td className="px-3 py-2">
                                            {r.reason}
                                            {r.note && <div className="text-xs text-slate-500">{r.note}</div>}
                                            {r.expires_on && <div className="text-xs text-slate-500">{r.expired ? 'Expired' : 'Until'} {r.expires_on}</div>}
                                        </td>
                                        {showBrands && <td className="hidden px-3 py-2 md:table-cell">{r.brand}</td>}
                                        <td className="hidden px-3 py-2 md:table-cell">
                                            {r.added_on} · {r.added_by ?? '—'}
                                            {r.source === 'csv' && ' (CSV)'}
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {r.can_delete && (
                                                <button
                                                    onClick={() => confirm(`Allow mail to ${r.address} again?`) && router.delete(`/suppressions/${r.id}`, { preserveScroll: true })}
                                                    className="text-xs text-red-700 underline"
                                                >
                                                    Remove
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {rows.links.length > 3 && (
                        <nav className="flex flex-wrap gap-1 text-sm">
                            {rows.links.map((l, i) =>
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
            </main>
        </Layout>
    );
}
