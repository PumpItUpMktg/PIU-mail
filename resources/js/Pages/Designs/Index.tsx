import { Head, router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import Layout from '../../components/Layout';

type Design = { id: string; name: string; brand: string | null; size: string; front: string; back: string; active: boolean };
type Props = {
    designs: Design[];
    brands: { id: string; name: string }[];
    sizes: { value: string; label: string }[];
    canManage: boolean;
};

export default function Designs({ designs, brands, sizes, canManage }: Props) {
    const form = useForm({ brand_id: brands[0]?.id ?? '', name: '', size: '6x9', front: '', back: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/designs', { preserveScroll: true, onSuccess: () => form.reset('name', 'front', 'back') });
    };
    const input = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm';

    return (
        <Layout>
            <Head title="Postcard designs" />
            <main className="mx-auto max-w-5xl space-y-4 p-4">
                <div>
                    <h1 className="text-xl font-semibold text-slate-900">Postcard designs</h1>
                    <p className="text-sm text-slate-600">
                        Each design is one brand's artwork for one size. Front and back are a Lob template ID (<code>tmpl_…</code>, made in Lob's template editor) or an
                        https link to a PDF or image at the size with bleed. Put the return address in the artwork; Lob prints "Current Resident" and the address on the back.
                    </p>
                </div>

                {canManage && (
                    <form onSubmit={submit} className="grid gap-3 rounded border border-slate-200 bg-white p-4 md:grid-cols-2">
                        <label className="block text-sm">
                            <span className="text-slate-700">Brand</span>
                            <select value={form.data.brand_id} onChange={(e) => form.setData('brand_id', e.target.value)} className={input}>
                                {brands.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="block text-sm">
                            <span className="text-slate-700">Size (First Class, print + postage)</span>
                            <select value={form.data.size} onChange={(e) => form.setData('size', e.target.value)} className={input}>
                                {sizes.map((s) => (
                                    <option key={s.value} value={s.value}>
                                        {s.label}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="block text-sm md:col-span-2">
                            <span className="text-slate-700">Name</span>
                            <input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} placeholder="e.g. Wet basement offer, winter" maxLength={80} className={input} required />
                        </label>
                        <label className="block text-sm">
                            <span className="text-slate-700">Front</span>
                            <input value={form.data.front} onChange={(e) => form.setData('front', e.target.value)} placeholder="tmpl_… or https://…pdf" className={input} required />
                            {form.errors.front && <span className="text-red-700">{form.errors.front}</span>}
                        </label>
                        <label className="block text-sm">
                            <span className="text-slate-700">Back</span>
                            <input value={form.data.back} onChange={(e) => form.setData('back', e.target.value)} placeholder="tmpl_… or https://…pdf" className={input} required />
                            {form.errors.back && <span className="text-red-700">{form.errors.back}</span>}
                        </label>
                        {form.errors.brand_id && <p className="text-sm text-red-700 md:col-span-2">{form.errors.brand_id}</p>}
                        <div className="md:col-span-2">
                            <button disabled={form.processing} className="rounded bg-slate-900 px-4 py-2 text-sm text-white disabled:opacity-50">
                                Save design
                            </button>
                            <span className="ml-3 text-xs text-slate-500">Check it renders: php artisan piu:check-lob --proof=DESIGN_ID (test key)</span>
                        </div>
                    </form>
                )}

                <div className="overflow-x-auto rounded border border-slate-200 bg-white">
                    <table className="w-full text-left text-sm">
                        <thead className="bg-slate-50 text-slate-600">
                            <tr>
                                <th className="px-3 py-2">Design</th>
                                <th className="px-3 py-2">Brand</th>
                                <th className="px-3 py-2">Size</th>
                                <th className="hidden px-3 py-2 md:table-cell">Front / back</th>
                                <th className="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {designs.length === 0 && (
                                <tr>
                                    <td colSpan={5} className="px-3 py-6 text-center text-slate-500">
                                        No designs yet.
                                    </td>
                                </tr>
                            )}
                            {designs.map((d) => (
                                <tr key={d.id} className={d.active ? '' : 'text-slate-400'}>
                                    <td className="px-3 py-2">
                                        {d.name}
                                        <div className="font-mono text-[10px] text-slate-400">{d.id}</div>
                                    </td>
                                    <td className="px-3 py-2">{d.brand}</td>
                                    <td className="px-3 py-2">{d.size.replace('x', '×')}</td>
                                    <td className="hidden max-w-xs truncate px-3 py-2 font-mono text-xs md:table-cell">
                                        {d.front}
                                        <br />
                                        {d.back}
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        {canManage && (
                                            <button
                                                onClick={() => router.patch(`/designs/${d.id}`, { active: !d.active }, { preserveScroll: true })}
                                                className="text-xs underline"
                                            >
                                                {d.active ? 'Turn off' : 'Turn on'}
                                            </button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </main>
        </Layout>
    );
}
