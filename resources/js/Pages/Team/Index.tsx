import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import Layout from '../../components/Layout';

type Tech = { id: string; name: string; email: string; active: boolean; joby_field_worker_id: string | null; joby_label: string | null };
type Worker = { id: string; label: string };
type Props = { techs: Tech[]; workers: Worker[] };

const input = 'w-full rounded border border-slate-300 px-3 py-2 text-sm';

function WorkerSelect({ value, workers, onChange }: { value: string; workers: Worker[]; onChange: (v: string) => void }) {
    return (
        <select value={value} onChange={(e) => onChange(e.target.value)} className={input}>
            <option value="">Not linked (sees no Joby jobs)</option>
            {workers.map((w) => (
                <option key={w.id} value={w.id}>
                    {w.label}
                </option>
            ))}
        </select>
    );
}

export default function Team({ techs, workers }: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const add = useForm({ name: '', email: '', password: '', joby_field_worker_id: '' });
    const [editing, setEditing] = useState<string | null>(null);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        add.post('/team', { preserveScroll: true, onSuccess: () => add.reset() });
    };

    return (
        <Layout>
            <Head title="Team" />
            <main className="mx-auto max-w-4xl space-y-6 p-4">
                <div>
                    <h1 className="text-xl font-semibold text-slate-900">Team</h1>
                    <p className="text-sm text-slate-600">
                        Field techs sign in to see the Joby jobs assigned to them, build a Target Area around a finished job and send it to Office to approve. Techs can't
                        approve or send postcards.
                    </p>
                </div>

                <section className="overflow-x-auto rounded border border-slate-200 bg-white">
                    <table className="w-full text-sm">
                        <thead className="bg-slate-50 text-left text-slate-600">
                            <tr>
                                <th className="px-3 py-2">Tech</th>
                                <th className="px-3 py-2">Joby field worker</th>
                                <th className="px-3 py-2">Login</th>
                                <th className="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {techs.length === 0 && (
                                <tr>
                                    <td colSpan={4} className="px-3 py-4 text-slate-500">
                                        No techs yet. Add one below.
                                    </td>
                                </tr>
                            )}
                            {techs.map((t) =>
                                editing === t.id ? (
                                    <EditRow key={t.id} tech={t} workers={workers} onDone={() => setEditing(null)} />
                                ) : (
                                    <tr key={t.id} className={t.active ? '' : 'text-slate-400'}>
                                        <td className="px-3 py-2">
                                            <div className="font-medium">{t.name}</div>
                                            <div className="text-xs text-slate-500">{t.email}</div>
                                        </td>
                                        <td className="px-3 py-2">{t.joby_label ?? <span className="text-amber-700">Not linked</span>}</td>
                                        <td className="px-3 py-2">{t.active ? 'Active' : 'Switched off'}</td>
                                        <td className="space-x-3 px-3 py-2 text-right whitespace-nowrap">
                                            <button onClick={() => setEditing(t.id)} className="text-xs underline">
                                                Edit
                                            </button>
                                            <button onClick={() => router.patch(`/team/${t.id}`, { active: !t.active }, { preserveScroll: true })} className="text-xs underline">
                                                {t.active ? 'Switch off' : 'Switch on'}
                                            </button>
                                        </td>
                                    </tr>
                                ),
                            )}
                        </tbody>
                    </table>
                </section>

                <form onSubmit={submit} className="space-y-3 rounded border border-slate-200 bg-white p-4">
                    <h2 className="font-semibold text-slate-900">Add a tech</h2>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="block text-sm">
                            <span className="text-slate-700">Name</span>
                            <input value={add.data.name} onChange={(e) => add.setData('name', e.target.value)} className={`mt-1 ${input}`} required />
                            {errors.name && <span className="text-xs text-red-700">{errors.name}</span>}
                        </label>
                        <label className="block text-sm">
                            <span className="text-slate-700">Email (their sign-in)</span>
                            <input type="email" value={add.data.email} onChange={(e) => add.setData('email', e.target.value)} className={`mt-1 ${input}`} required />
                            {errors.email && <span className="text-xs text-red-700">{errors.email}</span>}
                        </label>
                        <label className="block text-sm">
                            <span className="text-slate-700">Password (at least 12 characters)</span>
                            <input type="text" value={add.data.password} onChange={(e) => add.setData('password', e.target.value)} className={`mt-1 ${input}`} required minLength={12} autoComplete="new-password" />
                            {errors.password && <span className="text-xs text-red-700">{errors.password}</span>}
                        </label>
                        <label className="block text-sm">
                            <span className="text-slate-700">Joby field worker</span>
                            <div className="mt-1">
                                <WorkerSelect value={add.data.joby_field_worker_id} workers={workers} onChange={(v) => add.setData('joby_field_worker_id', v)} />
                            </div>
                            {errors.joby_field_worker_id && <span className="text-xs text-red-700">{errors.joby_field_worker_id}</span>}
                        </label>
                    </div>
                    <p className="text-xs text-slate-500">The list shows every field worker on your Joby jobs (first name + the start of Joby's ID, in case two share a name).</p>
                    <button disabled={add.processing} className="rounded bg-slate-900 px-4 py-2 text-sm text-white disabled:opacity-50">
                        Add tech
                    </button>
                </form>
            </main>
        </Layout>
    );
}

function EditRow({ tech, workers, onDone }: { tech: Tech; workers: Worker[]; onDone: () => void }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const form = useForm({ name: tech.name, email: tech.email, password: '', joby_field_worker_id: tech.joby_field_worker_id ?? '' });
    const save = (e: FormEvent) => {
        e.preventDefault();
        form.patch(`/team/${tech.id}`, { preserveScroll: true, onSuccess: onDone });
    };
    return (
        <tr>
            <td colSpan={4} className="bg-slate-50 px-3 py-3">
                <form onSubmit={save} className="grid gap-2 sm:grid-cols-2">
                    <input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className={input} required aria-label="Name" />
                    <input type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} className={input} required aria-label="Email" />
                    <input type="text" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} className={input} placeholder="New password (leave blank to keep)" minLength={12} autoComplete="new-password" />
                    <WorkerSelect value={form.data.joby_field_worker_id} workers={workers} onChange={(v) => form.setData('joby_field_worker_id', v)} />
                    {(errors.email || errors.password || errors.name) && <p className="text-xs text-red-700 sm:col-span-2">{errors.email ?? errors.password ?? errors.name}</p>}
                    <div className="space-x-2 sm:col-span-2">
                        <button disabled={form.processing} className="rounded bg-slate-900 px-3 py-1.5 text-sm text-white disabled:opacity-50">
                            Save
                        </button>
                        <button type="button" onClick={onDone} className="text-sm underline">
                            Cancel
                        </button>
                    </div>
                </form>
            </td>
        </tr>
    );
}
