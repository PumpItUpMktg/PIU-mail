import { Link, router, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import type { SharedProps } from '../lib/types';

export default function Layout({ children, full = false }: { children: ReactNode; full?: boolean }) {
    const { auth, flash } = usePage<SharedProps>().props;
    const path = usePage().url;

    const nav = (href: string, label: string) => {
        const active = href === '/' ? path === '/' : path.startsWith(href);
        return (
            <Link href={href} className={`rounded px-2 py-1 text-sm ${active ? 'bg-white/15 text-white' : 'text-slate-300 hover:text-white'}`}>
                {label}
            </Link>
        );
    };

    return (
        <div className={`flex flex-col bg-slate-50 ${full ? 'h-dvh' : 'min-h-dvh'}`}>
            <header className="flex flex-wrap items-center gap-x-4 gap-y-1 bg-slate-900 px-4 py-2">
                <span className="font-semibold text-white">PIU-mail</span>
                <nav className="flex flex-wrap gap-1">
                    {nav('/', 'New Target Area')}
                    {nav('/target-areas', 'Target Areas')}
                    {nav('/joby', auth?.isTech ? 'My jobs' : 'Joby jobs')}
                    {nav('/suppressions', 'Do not mail')}
                    {nav('/designs', 'Postcards')}
                    {auth?.canManageTeam && nav('/team', 'Team')}
                </nav>
                {auth && (
                    <div className="ml-auto flex items-center gap-3 text-sm text-slate-300">
                        <span className="hidden sm:inline">
                            {auth.name} · {auth.role}
                            {auth.company ? ` · ${auth.company}` : ''}
                        </span>
                        <button onClick={() => router.post('/logout')} className="text-slate-300 hover:text-white">
                            Sign out
                        </button>
                    </div>
                )}
            </header>
            {flash.success && <div className="bg-green-50 px-4 py-2 text-sm text-green-800">{flash.success}</div>}
            <div className={full ? 'min-h-0 flex-1' : 'flex-1'}>{children}</div>
        </div>
    );
}
