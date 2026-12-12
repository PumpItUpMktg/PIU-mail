import { router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';

export type Owners = { homes: number; named: number; with_contact: number; traced_at: string | null; code_cities: number };

/**
 * Owner names for one Target Area. Download the homes for Tracerfy, run the
 * trace on Tracerfy's site, then upload Tracerfy's results file here. Names go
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

    return (
        <section className="space-y-2 rounded border border-slate-200 bg-white p-3 text-sm">
            <h2 className="font-medium text-slate-900">Owner names</h2>
            <p className="text-slate-700">
                {owners.named} of {owners.homes} homes have an owner name
                {owners.named > 0 && <>, {owners.with_contact} with a phone or email</>}
                {owners.traced_at && <span className="text-slate-500"> · traced {owners.traced_at}</span>}
            </p>
            {canUpload && (
                <>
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
