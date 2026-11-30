import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

export default function Login() {
    const form = useForm({ email: '', password: '', remember: true });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/login', { onFinish: () => form.reset('password') });
    };

    return (
        <main className="flex min-h-dvh items-center justify-center bg-slate-100 px-4">
            <Head title="Sign in" />
            <form onSubmit={submit} className="w-full max-w-sm space-y-4 rounded-lg bg-white p-6 shadow">
                <h1 className="text-xl font-semibold text-slate-900">Sign in to PIU-mail</h1>
                <label className="block text-sm">
                    <span className="text-slate-700">Email</span>
                    <input
                        type="email"
                        autoComplete="username"
                        value={form.data.email}
                        onChange={(e) => form.setData('email', e.target.value)}
                        className="mt-1 w-full rounded border border-slate-300 px-3 py-2"
                        required
                        autoFocus
                    />
                </label>
                <label className="block text-sm">
                    <span className="text-slate-700">Password</span>
                    <input
                        type="password"
                        autoComplete="current-password"
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                        className="mt-1 w-full rounded border border-slate-300 px-3 py-2"
                        required
                    />
                </label>
                {form.errors.email && <p className="text-sm text-red-700">{form.errors.email}</p>}
                <label className="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" checked={form.data.remember} onChange={(e) => form.setData('remember', e.target.checked)} />
                    Keep me signed in
                </label>
                <button disabled={form.processing} className="w-full rounded bg-slate-900 px-4 py-2 font-medium text-white disabled:opacity-50">
                    Sign in
                </button>
            </form>
        </main>
    );
}
