import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import Layout from '../../components/Layout';

type Row = {
    parcel_id: string;
    address: string;
    city: string;
    name: string | null;
    owner_occupied: boolean | null;
    mail_address: string | null;
    phones: number;
    emails: number;
    status: 'pending' | 'approved' | 'rejected' | 'not_found';
    traced_at: string | null;
};

type Props = { area: { id: string; name: string }; homes: Row[]; canReview: boolean };

const STATUS: Record<Row['status'], string> = {
    pending: 'Waiting for review',
    approved: 'Approved',
    rejected: 'Set aside',
    not_found: 'No name found',
};

/**
 * Review owner names after a trace or upload. Ticked names go on postcards and
 * into Joby; unticked ones mail as "Current Resident". A home the owner doesn't
 * live in starts unticked.
 */
export default function Owners({ area, homes, canReview }: Props) {
    const named = homes.filter((h) => h.status !== 'not_found');
    const start = () =>
        new Set(named.filter((h) => h.status === 'approved' || (h.status === 'pending' && h.owner_occupied)).map((h) => h.parcel_id));
    const [ticked, setTicked] = useState<Set<string>>(start);
    const [saving, setSaving] = useState(false);

    const counts = useMemo(
        () => ({
            pending: named.filter((h) => h.status === 'pending').length,
            occupied: named.filter((h) => h.owner_occupied).length,
            notFound: homes.length - named.length,
        }),
        [homes],
    );

    const toggle = (id: string) =>
        setTicked((t) => {
            const next = new Set(t);
            if (next.has(id)) next.delete(id);
            else next.add(id);
            return next;
        });
    const pick = (rows: Row[]) => setTicked(new Set(rows.map((h) => h.parcel_id)));

    function save() {
        setSaving(true);
        router.put(`/target-areas/${area.id}/owners`, { approved: [...ticked] }, { onFinish: () => setSaving(false) });
    }

    return (
        <Layout>
            <Head title={`Owner names · ${area.name}`} />
            <div className="mx-auto max-w-5xl space-y-4 p-4">
                <div>
                    <Link href={`/target-areas/${area.id}`} className="text-sm text-slate-600 underline">
                        Back to {area.name}
                    </Link>
                    <h1 className="mt-1 font-mono text-xl font-semibold">Owner names · {area.name}</h1>
                    <p className="text-sm text-slate-600">
                        {named.length} of {homes.length} homes have an owner name, {counts.occupied} owner-occupied, {counts.pending} waiting for
                        review. Ticked names go on postcards and into Joby; the rest mail as "Current Resident".
                    </p>
                </div>

                {canReview && named.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2 rounded border border-slate-200 bg-white p-3 text-sm">
                        <span className="text-slate-700">{ticked.size} ticked</span>
                        <button onClick={() => pick(named)} className="rounded border border-slate-300 px-3 py-1.5">
                            Tick all named
                        </button>
                        <button onClick={() => pick(named.filter((h) => h.owner_occupied))} className="rounded border border-slate-300 px-3 py-1.5">
                            Tick owner-occupied
                        </button>
                        <button onClick={() => pick([])} className="rounded border border-slate-300 px-3 py-1.5">
                            None
                        </button>
                        <button onClick={save} disabled={saving} className="ml-auto rounded bg-green-700 px-3 py-1.5 text-white disabled:opacity-50">
                            {saving ? 'Saving…' : `Approve ${ticked.size} ticked`}
                        </button>
                    </div>
                )}
                {!canReview && <p className="text-sm text-slate-500">Approve the Target Area first to review its owner names.</p>}

                <div className="overflow-x-auto rounded border border-slate-200 bg-white">
                    <table className="w-full text-left text-sm">
                        <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                            <tr>
                                <th className="p-2"></th>
                                <th className="p-2">Home</th>
                                <th className="p-2">Owner</th>
                                <th className="p-2">Owner-occupied</th>
                                <th className="p-2">Phone / email</th>
                                <th className="p-2">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            {homes.map((h) => (
                                <tr key={h.parcel_id} className="border-t border-slate-100 align-top">
                                    <td className="p-2">
                                        {h.status !== 'not_found' && (
                                            <input
                                                type="checkbox"
                                                aria-label={`Approve ${h.address}`}
                                                checked={ticked.has(h.parcel_id)}
                                                disabled={!canReview}
                                                onChange={() => toggle(h.parcel_id)}
                                            />
                                        )}
                                    </td>
                                    <td className="p-2">
                                        {h.address}
                                        <div className="text-xs text-slate-500">{h.city}</div>
                                    </td>
                                    <td className="p-2">{h.name ?? <span className="text-slate-400">none</span>}</td>
                                    <td className="p-2">
                                        {h.owner_occupied === null ? (
                                            <span className="text-slate-400">n/a</span>
                                        ) : h.owner_occupied ? (
                                            'Yes'
                                        ) : (
                                            <>
                                                <span className="text-amber-800">No</span>
                                                {h.mail_address && <div className="text-xs text-slate-500">Mails to {h.mail_address}</div>}
                                            </>
                                        )}
                                    </td>
                                    <td className="p-2">
                                        {h.status === 'not_found' ? '' : `${h.phones} phone${h.phones === 1 ? '' : 's'}, ${h.emails} email${h.emails === 1 ? '' : 's'}`}
                                    </td>
                                    <td className="p-2">
                                        {STATUS[h.status]}
                                        {h.traced_at && <div className="text-xs text-slate-500">traced {h.traced_at}</div>}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </Layout>
    );
}
