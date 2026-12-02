import { Head, router, useForm } from '@inertiajs/react';
import { useShowBrands } from '../../lib/brands';
import { useEffect, useState, type FormEvent } from 'react';
import Layout from '../../components/Layout';
import PostcardPreview from '../../components/PostcardPreview';
import { getJson } from '../../lib/http';

type Design = { id: string; name: string; brand: string | null; size: string; kind: 'artwork' | 'starter'; front: string | null; back: string | null; active: boolean };
type BrandOption = { id: string; name: string; phone: string | null; website_url: string | null; primary_color: string | null };
type Props = {
    designs: Design[];
    brands: BrandOption[];
    sizes: { value: string; label: string }[];
    canManage: boolean;
    sample_street: string;
};
type Preview = { front: string; back: string; inches: [number, number] };

const input = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm';

export default function Designs({ designs, brands, sizes, canManage, sample_street }: Props) {
    const showBrands = useShowBrands();
    const [mode, setMode] = useState<'starter' | 'artwork'>('starter');
    const [viewing, setViewing] = useState<{ name: string; preview: Preview } | null>(null);

    const view = async (d: Design) => setViewing({ name: d.name, preview: await getJson<Preview>(`/designs/${d.id}/preview`) });

    return (
        <Layout>
            <Head title="Postcard designs" />
            <main className="mx-auto max-w-6xl space-y-4 p-4">
                <div>
                    <h1 className="text-xl font-semibold text-slate-900">Postcard designs</h1>
                    <p className="text-sm text-slate-600">Each design is one postcard at one size. Lob prints "Current Resident" and the address on the back.</p>
                </div>

                {canManage && (
                    <section className="rounded border border-slate-200 bg-white">
                        <div className="flex border-b border-slate-200 text-sm">
                            {(['starter', 'artwork'] as const).map((m) => (
                                <button key={m} onClick={() => setMode(m)} className={`px-4 py-2 ${mode === m ? 'border-b-2 border-slate-900 font-medium' : 'text-slate-500'}`}>
                                    {m === 'starter' ? 'Starter design (no artwork needed)' : 'My own artwork'}
                                </button>
                            ))}
                        </div>
                        <div className="p-4">{mode === 'starter' ? <StarterForm brands={brands} sizes={sizes} sampleStreet={sample_street} /> : <ArtworkForm brands={brands} sizes={sizes} />}</div>
                    </section>
                )}

                {viewing && (
                    <section className="space-y-2 rounded border border-slate-200 bg-white p-4">
                        <div className="flex justify-between">
                            <h2 className="font-medium text-slate-900">{viewing.name}</h2>
                            <button onClick={() => setViewing(null)} className="text-sm text-slate-500">
                                Close
                            </button>
                        </div>
                        <div className="grid gap-4 md:grid-cols-2">
                            <PostcardPreview html={viewing.preview.front} inches={viewing.preview.inches} label="Front" />
                            <PostcardPreview html={viewing.preview.back} inches={viewing.preview.inches} label="Back" />
                        </div>
                    </section>
                )}

                <div className="overflow-x-auto rounded border border-slate-200 bg-white">
                    <table className="w-full text-left text-sm">
                        <thead className="bg-slate-50 text-slate-600">
                            <tr>
                                <th className="px-3 py-2">Design</th>
                                {showBrands && <th className="px-3 py-2">Brand</th>}
                                <th className="px-3 py-2">Size</th>
                                <th className="hidden px-3 py-2 md:table-cell">Artwork</th>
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
                                    {showBrands && <td className="px-3 py-2">{d.brand}</td>}
                                    <td className="px-3 py-2">{d.size.replace('x', '×')}</td>
                                    <td className="hidden max-w-xs truncate px-3 py-2 text-xs md:table-cell">
                                        {d.kind === 'starter' ? (
                                            <button onClick={() => view(d)} className="underline">
                                                Starter layout: preview
                                            </button>
                                        ) : (
                                            <span className="font-mono">
                                                {d.front}
                                                <br />
                                                {d.back}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        {canManage && (
                                            <button onClick={() => router.patch(`/designs/${d.id}`, { active: !d.active }, { preserveScroll: true })} className="text-xs underline">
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

function StarterForm({ brands, sizes, sampleStreet }: { brands: BrandOption[]; sizes: Props['sizes']; sampleStreet: string }) {
    const first = brands[0];
    const form = useForm({
        kind: 'starter',
        brand_id: first?.id ?? '',
        name: '',
        size: '6x9',
        headline: 'We just fixed a wet basement on {street}',
        offer: '',
        body: 'Homes like yours were built the same way, so they tend to have the same problems. We are already in the neighborhood.',
        cta: 'Call for a free inspection',
        phone: first?.phone ?? '',
        website: first?.website_url ?? '',
        color: first?.primary_color ?? '#0f4c81',
        photo_url: '',
    });
    const [preview, setPreview] = useState<Preview | null>(null);
    const [error, setError] = useState<string | null>(null);

    // Brand defaults (phone, website, colour) when the brand changes.
    useEffect(() => {
        const b = brands.find((x) => x.id === form.data.brand_id);
        if (b) form.setData((d) => ({ ...d, phone: b.phone ?? d.phone, website: b.website_url ?? d.website, color: b.primary_color ?? d.color }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [form.data.brand_id]);

    useEffect(() => {
        const t = window.setTimeout(() => {
            const { kind: _k, name: _n, ...fields } = form.data;
            getJson<Preview>('/designs/preview', fields)
                .then((p) => (setPreview(p), setError(null)))
                .catch((e) => setError(e.message));
        }, 300);
        return () => window.clearTimeout(t);
    }, [form.data]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/designs', { preserveScroll: true, onSuccess: () => form.setData('name', '') });
    };
    const field = (key: keyof typeof form.data, label: string, props: { placeholder?: string; maxLength?: number; textarea?: boolean } = {}) => (
        <label className="block text-sm">
            <span className="text-slate-700">{label}</span>
            {props.textarea ? (
                <textarea value={form.data[key]} onChange={(e) => form.setData(key, e.target.value)} rows={3} maxLength={props.maxLength} className={input} />
            ) : (
                <input value={form.data[key]} onChange={(e) => form.setData(key, e.target.value)} placeholder={props.placeholder} maxLength={props.maxLength} className={input} />
            )}
            {form.errors[key] && <span className="text-red-700">{form.errors[key]}</span>}
        </label>
    );

    return (
        <form onSubmit={submit} className="grid gap-6 lg:grid-cols-[22rem_1fr]">
            <div className="space-y-3">
                <div className="grid grid-cols-2 gap-2">
                    {brands.length > 1 && (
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
                    )}
                    <label className="block text-sm">
                        <span className="text-slate-700">Size</span>
                        <select value={form.data.size} onChange={(e) => form.setData('size', e.target.value)} className={input}>
                            {sizes.map((s) => (
                                <option key={s.value} value={s.value}>
                                    {s.label}
                                </option>
                            ))}
                        </select>
                    </label>
                </div>
                {field('headline', 'Headline', { maxLength: 70 })}
                <p className="-mt-2 text-xs text-slate-500">Write {'{street}'} to print each home's own street (preview shows "{sampleStreet}").</p>
                {field('offer', 'Offer (optional)', { placeholder: 'e.g. $100 off a new sump pump', maxLength: 60 })}
                {field('body', 'Back text', { maxLength: 280, textarea: true })}
                {field('cta', 'Call to action', { maxLength: 50 })}
                <div className="grid grid-cols-2 gap-2">
                    {field('phone', 'Phone', { maxLength: 20 })}
                    {field('website', 'Website', { maxLength: 60 })}
                </div>
                <div className="grid grid-cols-[6rem_1fr] gap-2">
                    <label className="block text-sm">
                        <span className="text-slate-700">Colour</span>
                        <input type="color" value={form.data.color} onChange={(e) => form.setData('color', e.target.value)} className="mt-1 h-10 w-full rounded border border-slate-300" />
                    </label>
                    {field('photo_url', 'Photo link (optional, https)', { placeholder: 'https://…jpg' })}
                </div>
                {field('name', 'Design name', { placeholder: 'e.g. Wet basement, neighbors, 6x9', maxLength: 80 })}
                {form.errors.brand_id && <p className="text-sm text-red-700">{form.errors.brand_id}</p>}
                <button disabled={form.processing} className="rounded bg-slate-900 px-4 py-2 text-sm text-white disabled:opacity-50">
                    Save design
                </button>
                <p className="text-xs text-slate-500">The return address printed on the back is the brand's (Filament → Brands).</p>
            </div>
            <div className="space-y-3">
                {error && <p className="text-sm text-red-700">{error}</p>}
                {preview && (
                    <>
                        <PostcardPreview html={preview.front} inches={preview.inches} label={`Front (${form.data.size.replace('x', '×')} with bleed)`} />
                        <PostcardPreview html={preview.back} inches={preview.inches} label="Back: the dashed box shows where Lob prints the address and postage (not printed)" />
                    </>
                )}
            </div>
        </form>
    );
}

function ArtworkForm({ brands, sizes }: { brands: BrandOption[]; sizes: Props['sizes'] }) {
    const form = useForm({ kind: 'artwork', brand_id: brands[0]?.id ?? '', name: '', size: '6x9', front: '', back: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/designs', { preserveScroll: true, onSuccess: () => form.reset('name', 'front', 'back') });
    };

    return (
        <form onSubmit={submit} className="grid gap-3 md:grid-cols-2">
            <p className="text-sm text-slate-600 md:col-span-2">
                Front and back are a Lob template ID (<code>tmpl_…</code>, made in Lob's template editor) or an https link to a PDF or image at the size with bleed. Put the return address in
                the artwork and keep Lob's address area on the back clear.
            </p>
            {brands.length > 1 && (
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
            )}
            <label className="block text-sm">
                <span className="text-slate-700">Size</span>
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
                <input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} maxLength={80} className={input} required />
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
            </div>
        </form>
    );
}
