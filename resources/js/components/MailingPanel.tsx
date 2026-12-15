import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { getJson } from '../lib/http';

export type MailingRow = {
    id: string;
    name: string;
    status: string;
    test_mode: boolean;
    mail_date: string | null;
    size: string | null;
    counts: Record<string, number>;
};
export type DesignOption = { id: string; name: string; size: string };
type Estimate = {
    homes: number;
    blocked: { suppressed: number; recently_mailed: number; county_off?: number };
    price_per_card: number;
    postcards: number;
    verification_max: number;
    total_max: number;
};

const STATUS: Record<string, string> = { scheduled: 'Scheduled', sending: 'Sending', sent: 'Sent to Lob', cancelled: 'Cancelled' };
const usd = (n: number) => `$${n.toFixed(2)}`;
const todayNJ = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/New_York' }).format(new Date());

/** Mailings of an approved Target Area: list + "Mail this area" with the cost shown before confirming. */
export default function MailingPanel(props: {
    areaId: string;
    canMail: boolean;
    mailings: MailingRow[];
    designs: DesignOption[];
    lob: { configured: boolean; test_mode: boolean };
}) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [open, setOpen] = useState(false);
    const [designId, setDesignId] = useState(props.designs[0]?.id ?? '');
    const [date, setDate] = useState(todayNJ());
    const [estimate, setEstimate] = useState<Estimate | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (!open || !designId || !date) return;
        setEstimate(null);
        getJson<Estimate>(`/target-areas/${props.areaId}/mailings/estimate`, { design_id: designId, mail_date: date })
            .then((e) => (setEstimate(e), setError(null)))
            .catch((e) => setError(e.message));
    }, [open, designId, date, props.areaId]);

    const confirmSend = () => {
        if (!estimate) return;
        const when = date === todayNJ() ? 'now' : `on ${date}`;
        const mode = props.lob.test_mode ? '\n\nTEST MODE: nothing is printed, mailed or billed.' : '';
        if (!confirm(`Send ${estimate.homes} postcards ${when}? Estimated up to ${usd(estimate.total_max)}.${mode}`)) return;
        setBusy(true);
        router.post(`/target-areas/${props.areaId}/mailings`, { design_id: designId, mail_date: date }, { onFinish: () => setBusy(false) });
    };

    return (
        <section className="space-y-3 rounded border border-slate-200 bg-white p-3 text-sm">
            <div className="flex items-center justify-between">
                <h2 className="font-medium text-slate-900">Mailings</h2>
                {props.canMail && !open && (
                    <button onClick={() => setOpen(true)} className="rounded bg-slate-900 px-3 py-1.5 text-white">
                        Mail this area…
                    </button>
                )}
            </div>
            {props.lob.test_mode && props.lob.configured && (
                <p className="rounded bg-amber-50 px-2 py-1 text-xs text-amber-900">Lob is in TEST MODE: postcards are rendered but never printed, mailed or billed.</p>
            )}

            {open && (
                <div className="space-y-2 rounded border border-slate-200 p-3">
                    {!props.lob.configured ? (
                        <p className="text-red-700">Lob is not set up yet (LOB_API_KEY).</p>
                    ) : props.designs.length === 0 ? (
                        <p className="text-slate-700">
                            No postcard design yet. <Link href="/designs" className="underline">Add one</Link>.
                        </p>
                    ) : (
                        <>
                            <label className="block">
                                <span className="text-slate-700">Postcard</span>
                                <select value={designId} onChange={(e) => setDesignId(e.target.value)} className="mt-1 w-full rounded border border-slate-300 px-2 py-2">
                                    {props.designs.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name} ({d.size.replace('x', '×')})
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block">
                                <span className="text-slate-700">Mail date</span>
                                <input type="date" value={date} min={todayNJ()} onChange={(e) => setDate(e.target.value)} className="mt-1 w-full rounded border border-slate-300 px-2 py-2" />
                            </label>
                            {error && <p className="text-red-700">{error}</p>}
                            {estimate && (
                                <div className="rounded bg-slate-50 p-2">
                                    <div>
                                        <span className="font-semibold">{estimate.homes}</span> postcards × {usd(estimate.price_per_card)} = <span className="font-semibold">{usd(estimate.postcards)}</span>
                                    </div>
                                    <div className="text-slate-600">
                                        Address checks: up to {usd(estimate.verification_max)} (first 300 a month are free)
                                    </div>
                                    <div className="mt-1 font-semibold">Estimated total: up to {usd(estimate.total_max)}</div>
                                    {estimate.blocked.suppressed + estimate.blocked.recently_mailed + (estimate.blocked.county_off ?? 0) > 0 && (
                                        <div className="mt-1 text-xs text-violet-800">
                                            Not mailed: {estimate.blocked.suppressed} do-not-mail, {estimate.blocked.recently_mailed} mailed in the last 90 days
                                            {(estimate.blocked.county_off ?? 0) > 0 && `, ${estimate.blocked.county_off} in a county where mailing isn't switched on yet`}.
                                        </div>
                                    )}
                                    <div className="mt-1 text-xs text-slate-500">Homes Lob finds undeliverable, or with no delivery to the door (PO Box-only ZIPs), are skipped and not charged.</div>
                                </div>
                            )}
                            {errors.mailing && <p className="text-red-700">{errors.mailing}</p>}
                            <div className="flex gap-2">
                                <button
                                    onClick={confirmSend}
                                    disabled={busy || !estimate || estimate.homes === 0}
                                    className="rounded bg-green-700 px-3 py-1.5 text-white disabled:opacity-50"
                                >
                                    {date === todayNJ() ? 'Send now' : 'Schedule'}
                                </button>
                                <button onClick={() => setOpen(false)} className="px-2 text-slate-600">
                                    Cancel
                                </button>
                            </div>
                        </>
                    )}
                </div>
            )}

            {props.mailings.length === 0 ? (
                <p className="text-slate-500">Not mailed yet.</p>
            ) : (
                <ul className="divide-y divide-slate-100">
                    {props.mailings.map((m) => (
                        <li key={m.id} className="py-1.5">
                            <Link href={`/mailings/${m.id}`} className="font-mono text-xs font-medium underline-offset-2 hover:underline">
                                {m.name}
                            </Link>
                            {m.test_mode && <span className="ml-1 rounded bg-amber-100 px-1 text-[10px] text-amber-900">TEST</span>}
                            <div className="text-xs text-slate-600">
                                {STATUS[m.status] ?? m.status} · {m.mail_date} · {m.size?.replace('x', '×')} · {m.counts.submitted ?? 0} sent
                                {(m.counts.pending ?? 0) > 0 && `, ${m.counts.pending} waiting`}
                                {(m.counts.undeliverable ?? 0) > 0 && `, ${m.counts.undeliverable} undeliverable`}
                                {(m.counts.no_door_delivery ?? 0) > 0 && `, ${m.counts.no_door_delivery} held (no door delivery)`}
                                {(m.counts.failed ?? 0) > 0 && `, ${m.counts.failed} failed`}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
