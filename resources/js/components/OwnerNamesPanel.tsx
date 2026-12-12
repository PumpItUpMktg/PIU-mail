import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

type TraceRun = {
    status: 'sending' | 'waiting' | 'done' | 'failed';
    practice: boolean;
    homes: number;
    credits_estimate: number;
    credits_deducted: number | null;
    result: { saved: number; no_name: number; blocked: number; not_in_area: number; rows: number } | null;
    error: string | null;
    started_at: string;
};

export type Owners = {
    homes: number;
    named: number;
    approved: number;
    pending: number;
    with_contact: number;
    traced_at: string | null;
    code_cities: number;
    trace: {
        homes: number;
        skipped_named: number;
        code_cities: number;
        credits: number;
        trace_type: string;
        practice: boolean;
        has_key: boolean;
        busy: boolean;
        last: TraceRun | null;
    };
};

/**
 * Owner names for one Target Area. "Trace owners" sends the homes to Tracerfy's
 * API (only after Confirm; it spends credits) and saves the results here. The
 * download/upload buttons do the same by hand on Tracerfy's site. Names go
 * on the postcards ("Jane Smith or Current Resident") and, after mailing, into
 * Joby as leads.
 */
export default function OwnerNamesPanel({ areaId, owners, canUpload }: { areaId: string; owners: Owners; canUpload: boolean }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const file = useRef<HTMLInputElement>(null);
    const [busy, setBusy] = useState(false);

    function upload(e: React.FormEvent) {
        e.preventDefault();
        const f = file.current?.files?.[0];
        if (!f) return;
        setBusy(true);
        router.post(`/target-areas/${areaId}/tracerfy`, { file: f }, {
            forceFormData: true,
            preserveScroll: true,
            onFinish: () => (setBusy(false), file.current && (file.current.value = '')),
        });
    }

    const last = owners.trace.last;
    const running = last !== null && (last.status === 'sending' || last.status === 'waiting');
    useEffect(() => {
        if (!running) return;
        const t = setInterval(() => router.reload({ only: ['owners'] }), 20000);
        return () => clearInterval(t);
    }, [running]);

    return (
        <section className="space-y-2 rounded border border-slate-200 bg-white p-3 text-sm">
            <h2 className="font-medium text-slate-900">Owner names</h2>
            <p className="text-slate-700">
                {owners.named} of {owners.homes} homes have an owner name
                {owners.named > 0 && <>, {owners.with_contact} with a phone or email</>}
                {owners.traced_at && <span className="text-slate-500"> · traced {owners.traced_at}</span>}
            </p>
            {owners.named > 0 && (
                <p className="text-slate-700">
                    {owners.approved} approved for postcards and Joby
                    {owners.pending > 0 && <span className="text-amber-800">, {owners.pending} waiting for review</span>}.{' '}
                    <Link href={`/target-areas/${areaId}/owners`} className="underline">
                        Review owner names
                    </Link>
                </p>
            )}
            {last && <LastTrace run={last} />}
            {canUpload && <TraceOwners areaId={areaId} trace={owners.trace} running={running} />}
            {canUpload && (
                <>
                    <p className="pt-1 text-xs font-medium uppercase tracking-wide text-slate-500">Or by hand on tracerfy.com</p>
                    <a href={`/target-areas/${areaId}/tracerfy`} className="inline-block rounded border border-slate-300 bg-white px-3 py-1.5">
                        Download for Tracerfy
                    </a>
                    {owners.code_cities > 0 && (
                        <p className="text-amber-800">
                            {owners.code_cities} homes have a county code instead of a town name. Fix the town in the file before uploading it to Tracerfy.
                        </p>
                    )}
                    <form onSubmit={upload} className="space-y-1.5">
                        <label className="block text-slate-700">
                            Tracerfy results file (CSV)
                            <input ref={file} type="file" accept=".csv,text/csv" className="mt-1 block w-full text-sm" />
                        </label>
                        <button disabled={busy} className="rounded bg-slate-900 px-3 py-1.5 text-white disabled:opacity-50">
                            {busy ? 'Uploading…' : 'Upload results'}
                        </button>
                        {(errors.tracerfy || errors.file) && <p className="text-red-700">{errors.tracerfy ?? errors.file}</p>}
                    </form>
                    <p className="text-xs text-slate-500">
                        Postcards read "Name or Current Resident" only when the owner lives at the home and the trace is under a year old.
                    </p>
                </>
            )}
        </section>
    );
}

function LastTrace({ run }: { run: TraceRun }) {
    const label = run.practice ? 'Practice trace' : 'Tracerfy trace';
    if (run.status === 'sending' || run.status === 'waiting') {
        return (
            <p className="text-slate-700">
                {label} of {run.homes} homes started {run.started_at}. Waiting for Tracerfy's results; this updates by itself.
            </p>
        );
    }
    if (run.status === 'failed') {
        return <p className="text-red-700">{label} from {run.started_at} stopped: {run.error}</p>;
    }
    const r = run.result;
    return (
        <p className="text-slate-700">
            {label} from {run.started_at}: {r?.saved ?? 0} of {run.homes} homes {run.practice ? 'found (fake data, nothing saved)' : 'got an owner name'}
            {r && r.no_name > 0 && <>, {r.no_name} missed</>}
            {r && r.not_in_area > 0 && <>, {r.not_in_area} not matched</>}
            {run.credits_deducted !== null && <>, {run.credits_deducted} credits used</>}.
        </p>
    );
}

function TraceOwners({ areaId, trace, running }: { areaId: string; trace: Owners['trace']; running: boolean }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [balance, setBalance] = useState<{ balance: number | null; error: string | null } | null>(null);

    function openConfirm() {
        setOpen(true);
        setBalance(null);
        fetch(`/target-areas/${areaId}/tracerfy/balance`, { headers: { Accept: 'application/json' } })
            .then((r) => r.json())
            .then(setBalance)
            .catch(() => setBalance({ balance: null, error: "Couldn't read the balance." }));
    }

    function confirm() {
        setBusy(true);
        router.post(`/target-areas/${areaId}/tracerfy/trace`, { homes: trace.homes }, {
            preserveScroll: true,
            onFinish: () => (setBusy(false), setOpen(false)),
        });
    }

    if (!trace.has_key) {
        return <p className="text-slate-500">To trace owners from here, save a Tracerfy API key in admin &gt; Tenants.</p>;
    }
    const short = balance?.balance != null && balance.balance < trace.credits;

    return (
        <div className="space-y-1.5">
            {trace.practice && <p className="text-amber-800">Practice mode: Tracerfy's test server, fake names, no credits, nothing saved.</p>}
            {!open ? (
                <button
                    type="button"
                    onClick={openConfirm}
                    disabled={running || trace.busy || trace.homes === 0}
                    className="rounded bg-slate-900 px-3 py-1.5 text-white disabled:opacity-50"
                >
                    Trace owners
                </button>
            ) : (
                <div className="space-y-1.5 rounded border border-slate-300 bg-slate-50 p-2.5">
                    <p className="font-medium text-slate-900">
                        Send {trace.homes} homes to Tracerfy ({trace.trace_type})?
                    </p>
                    <p className="text-slate-700">
                        About {trace.credits} credits{trace.practice && ' (none in practice mode)'}. Expect Tracerfy to charge for every home sent, found or not.
                        {balance === null && ' Reading your balance…'}
                        {balance?.balance != null && ` Balance: ${balance.balance.toLocaleString()} credits.`}
                        {balance?.error && ` ${balance.error}`}
                    </p>
                    {trace.skipped_named > 0 && <p className="text-slate-600">{trace.skipped_named} homes already have an owner name under a year old and are left out.</p>}
                    {trace.code_cities > 0 && (
                        <p className="text-amber-800">
                            {trace.code_cities} homes have a county code instead of a town name. They go with their ZIP but may miss.
                        </p>
                    )}
                    {short && <p className="text-red-700">The balance is lower than the estimate; Tracerfy may refuse the trace.</p>}
                    <div className="flex gap-2">
                        <button type="button" onClick={confirm} disabled={busy} className="rounded bg-slate-900 px-3 py-1.5 text-white disabled:opacity-50">
                            {busy ? 'Sending…' : `Confirm: trace ${trace.homes} homes`}
                        </button>
                        <button type="button" onClick={() => setOpen(false)} className="rounded border border-slate-300 bg-white px-3 py-1.5">
                            Cancel
                        </button>
                    </div>
                </div>
            )}
            {!running && trace.busy && <p className="text-slate-500">Another Tracerfy trace is running for this company. Wait for it to finish.</p>}
            {trace.homes === 0 && !running && <p className="text-slate-500">Every home here already has an owner name or can't be mailed.</p>}
            {errors.trace && <p className="text-red-700">{errors.trace}</p>}
        </div>
    );
}
