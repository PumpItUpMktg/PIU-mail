import { Head, Link, router, usePage } from '@inertiajs/react';
import { Fragment, useMemo, useState } from 'react';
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
    from_visitor: boolean;
    detail: Detail | null;
};

type Detail = {
    first_name: string;
    last_name: string;
    second_first_name: string;
    second_last_name: string;
    phones: { number: string; type: string; keep: boolean; do_not_call?: boolean; tags?: Tag[] }[];
    emails: { email: string; keep: boolean; check: Check | null }[];
    joby_phone: string | null;
    joby_phone_2: string | null;
    joby_email: string | null;
    edited_at: string | null;
};

type Check = { status: string; label: string; tone: 'good' | 'maybe' | 'bad' };

type Tag = { label: string; tone: Check['tone'] };

type EmailCheck = {
    to_check: number;
    has_key: boolean;
    recheck_days: number;
    last: { state: string; count?: number; checked?: number; set_aside?: number; error?: string | null; at?: string } | null;
};

type PhoneCheck = {
    to_check: number;
    dnc: number;
    line: number;
    status: number;
    name: number;
    reassigned: number;
    reassigned_on: boolean;
    reassigned_after_days: number;
    cents: number;
    has_tracerfy: boolean;
    has_twilio: boolean;
    dnc_recheck_days: number;
    recheck_days: number;
    running: boolean;
    last: {
        state: string;
        count?: number;
        dnc_sent?: number;
        dnc_checked?: number;
        do_not_call?: number;
        lines_checked?: number;
        statuses_checked?: number;
        names_checked?: number;
        reassigned_checked?: number;
        reassigned_error?: string | null;
        set_aside?: number;
        error?: string | null;
        at?: string;
    } | null;
};

type Props = {
    area: { id: string; name: string };
    homes: Row[];
    canReview: boolean;
    emailCheck: EmailCheck | null;
    phoneCheck: PhoneCheck | null;
};

const TONE: Record<Check['tone'], string> = {
    good: 'bg-green-50 text-green-800',
    maybe: 'bg-amber-50 text-amber-800',
    bad: 'bg-red-50 text-red-800',
};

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
export default function Owners({ area, homes, canReview, emailCheck, phoneCheck }: Props) {
    const named = homes.filter((h) => h.status !== 'not_found');
    const start = () => new Set(named.filter((h) => h.status === 'approved' || (h.status === 'pending' && h.owner_occupied)).map((h) => h.parcel_id));
    const [ticked, setTicked] = useState<Set<string>>(start);
    const [saving, setSaving] = useState(false);
    const [editing, setEditing] = useState<string | null>(null);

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
                {emailCheck && <CheckEmails areaId={area.id} check={emailCheck} />}
                {phoneCheck && <CheckPhones areaId={area.id} check={phoneCheck} />}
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
                                <th className="p-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            {homes.map((h) => (
                                <Fragment key={h.parcel_id}>
                                    <tr className="border-t border-slate-100 align-top">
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
                                            {h.status === 'not_found'
                                                ? ''
                                                : `${h.phones} phone${h.phones === 1 ? '' : 's'}, ${h.emails} email${h.emails === 1 ? '' : 's'}`}
                                        </td>
                                        <td className="p-2">
                                            {STATUS[h.status]}
                                            {h.traced_at && <div className="text-xs text-slate-500">{h.from_visitor ? 'website visitor' : 'traced'} {h.traced_at}</div>}
                                            {h.detail?.edited_at && <div className="text-xs text-slate-500">edited {h.detail.edited_at}</div>}
                                        </td>
                                        <td className="p-2">
                                            {canReview && h.detail && (
                                                <button
                                                    onClick={() => setEditing(editing === h.parcel_id ? null : h.parcel_id)}
                                                    className="rounded border border-slate-300 px-2 py-1 text-xs"
                                                >
                                                    {editing === h.parcel_id ? 'Close' : 'Edit'}
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                    {editing === h.parcel_id && h.detail && (
                                        <tr className="bg-slate-50">
                                            <td colSpan={7} className="p-3">
                                                <EditOwner areaId={area.id} home={h} detail={h.detail} onDone={() => setEditing(null)} />
                                            </td>
                                        </tr>
                                    )}
                                </Fragment>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </Layout>
    );
}

/** Preview of the postcard's name line, as HomeOwner::addresseeFor builds it (40 characters). */
/**
 * "Check emails": sends the kept emails of this area's named homes to
 * ZeroBounce after a confirm box with the count and the balance. Bad ones
 * (invalid, spam trap, do not mail) are set aside and can be ticked back on
 * Edit; each email gets a tag, and Joby gets the valid one used most recently
 * unless someone picked another.
 */
function CheckEmails({ areaId, check }: { areaId: string; check: EmailCheck }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [balance, setBalance] = useState<{ balance: number | null; error: string | null } | null>(null);
    const running = check.last?.state === 'queued' || check.last?.state === 'running';

    function openConfirm() {
        setOpen(true);
        setBalance(null);
        fetch(`/target-areas/${areaId}/owners/zerobounce/balance`, { headers: { Accept: 'application/json' } })
            .then((r) => r.json())
            .then(setBalance)
            .catch(() => setBalance({ balance: null, error: "Couldn't read the balance." }));
    }

    function confirm() {
        setBusy(true);
        router.post(
            `/target-areas/${areaId}/owners/check-emails`,
            { emails: check.to_check },
            { preserveScroll: true, onFinish: () => (setBusy(false), setOpen(false)) },
        );
    }

    if (!check.has_key) {
        return <p className="text-sm text-slate-500">To check emails with ZeroBounce, save a ZeroBounce API key in admin &gt; Tenants.</p>;
    }
    const last = check.last;
    const short = balance?.balance != null && balance.balance < check.to_check;

    return (
        <div className="space-y-1.5 rounded border border-slate-200 bg-white p-3 text-sm">
            {!open ? (
                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        onClick={openConfirm}
                        disabled={running || check.to_check === 0}
                        className="rounded bg-slate-900 px-3 py-1.5 text-white disabled:opacity-50"
                    >
                        Check emails
                    </button>
                    <span className="text-slate-600">
                        {running
                            ? `Checking ${last?.count ?? ''} emails with ZeroBounce… refresh in a minute.`
                            : check.to_check === 0
                              ? `Every kept email here was checked in the last ${check.recheck_days} days.`
                              : `${check.to_check} kept ${check.to_check === 1 ? 'email' : 'emails'} not checked in the last ${check.recheck_days} days.`}
                    </span>
                </div>
            ) : (
                <div className="space-y-1.5 rounded border border-slate-300 bg-slate-50 p-2.5">
                    <p className="font-medium text-slate-900">Check {check.to_check} emails with ZeroBounce?</p>
                    <p className="text-slate-700">
                        About {check.to_check} credits, one per email; ZeroBounce doesn't charge for results it can't tell.
                        {balance === null && ' Reading your balance…'}
                        {balance?.balance != null && ` Balance: ${balance.balance.toLocaleString()} credits.`}
                        {balance?.error && ` ${balance.error}`}
                    </p>
                    <p className="text-slate-600">Invalid, spam-trap and do-not-mail emails are set aside; you can tick one back on Edit.</p>
                    {short && <p className="text-red-700">The balance is lower than the count; ZeroBounce may stop partway.</p>}
                    <div className="flex gap-2">
                        <button
                            type="button"
                            onClick={confirm}
                            disabled={busy}
                            className="rounded bg-slate-900 px-3 py-1.5 text-white disabled:opacity-50"
                        >
                            {busy ? 'Sending…' : `Confirm: check ${check.to_check} emails`}
                        </button>
                        <button type="button" onClick={() => setOpen(false)} className="rounded border border-slate-300 bg-white px-3 py-1.5">
                            Cancel
                        </button>
                    </div>
                </div>
            )}
            {last?.state === 'done' && (last.checked ?? 0) > 0 && (
                <p className="text-slate-600">
                    Last check: {last.checked} emails, {last.set_aside ?? 0} set aside.
                </p>
            )}
            {last?.state === 'done' && last.error && <p className="text-red-700">The last check stopped: {last.error}</p>}
            {errors.check && <p className="text-red-700">{errors.check}</p>}
        </div>
    );
}

/**
 * "Check phones": Tracerfy's Do Not Call check first (2 cents a phone), then
 * Twilio line type on the numbers that passed (0.8 cents) and line status on
 * the mobiles (0.7 cents), caller name on the numbers that work (1 cent) and,
 * when turned on, reassigned number (2 cents). Do-not-call numbers never go to
 * Joby; numbers that aren't real, are disconnected or were reassigned are set
 * aside (tick them back on Edit).
 */
function CheckPhones({ areaId, check }: { areaId: string; check: PhoneCheck }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const last = check.last;
    const money = (cents: number) => '$' + (cents / 100).toFixed(2);

    function confirm() {
        setBusy(true);
        router.post(
            '/target-areas/' + areaId + '/owners/check-phones',
            { phones: check.to_check },
            { preserveScroll: true, onFinish: () => (setBusy(false), setOpen(false)) },
        );
    }

    if (!check.has_tracerfy || !check.has_twilio) {
        const missing = [!check.has_tracerfy && 'a Tracerfy API key', !check.has_twilio && 'a Twilio API key and secret'].filter(Boolean).join(' and ');
        return <p className="text-sm text-slate-500">To check phones, save {missing} in admin &gt; Tenants.</p>;
    }
    const waitingOnDnc = ['queued', 'sending', 'dnc'].includes(last?.state ?? '');
    const progress = waitingOnDnc
        ? 'Checking ' + (last?.count ?? '') + ' phones against Do Not Call lists with Tracerfy… this usually takes a few minutes; refresh to see.'
        : 'Checking line types and caller names with Twilio… refresh in a minute.';

    return (
        <div className="space-y-1.5 rounded border border-slate-200 bg-white p-3 text-sm">
            {!open ? (
                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        onClick={() => setOpen(true)}
                        disabled={check.running || check.to_check === 0}
                        className="rounded bg-slate-900 px-3 py-1.5 text-white disabled:opacity-50"
                    >
                        Check phones
                    </button>
                    <span className="text-slate-600">
                        {check.running
                            ? progress
                            : check.to_check === 0
                              ? 'Every kept phone here was checked recently.'
                              : check.to_check + ' kept ' + (check.to_check === 1 ? 'phone' : 'phones') + ' to check.'}
                    </span>
                </div>
            ) : (
                <div className="space-y-1.5 rounded border border-slate-300 bg-slate-50 p-2.5">
                    <p className="font-medium text-slate-900">Check {check.to_check} phones?</p>
                    <ul className="list-disc pl-5 text-slate-700">
                        {check.dnc > 0 && (
                            <li>
                                Do Not Call with Tracerfy: {check.dnc} phones, {check.dnc} credits (about {money(check.dnc * 2)}).
                            </li>
                        )}
                        {check.line > 0 && <li>Line type with Twilio: up to {check.line} numbers that pass, 0.8 cents each.</li>}
                        {check.status > 0 && <li>Line status with Twilio: up to {check.status} mobiles, 0.7 cents each.</li>}
                        {check.name > 0 && <li>Caller name with Twilio: up to {check.name} numbers that work, 1 cent each.</li>}
                        {check.reassigned > 0 && (
                            <li>Reassigned number with Twilio: up to {check.reassigned} numbers traced {check.reassigned_after_days}+ days ago, 2 cents each.</li>
                        )}
                    </ul>
                    <p className="text-slate-700">At most about {money(check.cents)} in all.</p>
                    <p className="text-slate-600">
                        Do-not-call numbers stay listed but never go to Joby. Numbers that aren't real or are disconnected are set aside; you can tick
                        one back on Edit. A number with someone else's caller name moves down the Joby order. Do Not Call is checked again after{' '}
                        {check.dnc_recheck_days} days, line type and caller name after {check.recheck_days}.
                        {check.reassigned_on
                            ? ' Numbers reassigned since the trace are set aside too.'
                            : ' Reassigned number is off (turn it on in admin > Tenants once Twilio approves it).'}
                    </p>
                    <div className="flex gap-2">
                        <button
                            type="button"
                            onClick={confirm}
                            disabled={busy}
                            className="rounded bg-slate-900 px-3 py-1.5 text-white disabled:opacity-50"
                        >
                            {busy ? 'Sending…' : 'Confirm: check ' + check.to_check + ' phones'}
                        </button>
                        <button type="button" onClick={() => setOpen(false)} className="rounded border border-slate-300 bg-white px-3 py-1.5">
                            Cancel
                        </button>
                    </div>
                </div>
            )}
            {last?.state === 'done' && (last.count ?? 0) > 0 && (
                <p className="text-slate-600">
                    Last check: {last.dnc_checked ?? 0} checked for Do Not Call, {last.do_not_call ?? 0} do not call, {last.lines_checked ?? 0} line
                    types, {last.statuses_checked ?? 0} mobile statuses, {last.names_checked ?? 0} caller names
                    {(last.reassigned_checked ?? 0) > 0 && <>, {last.reassigned_checked} reassigned checks</>}, {last.set_aside ?? 0} set aside.
                </p>
            )}
            {last?.state === 'done' && last.reassigned_error && <p className="text-amber-700">Reassigned check skipped: {last.reassigned_error}</p>}
            {last?.state === 'done' && last.error && <p className="text-red-700">The last check stopped: {last.error}</p>}
            {errors.phones && <p className="text-red-700">{errors.phones}</p>}
        </div>
    );
}

function addressee(first: string, last: string, first2: string, last2: string): string {
    const t = (v: string) => v.trim();
    const one = [t(first), t(last)].filter(Boolean).join(' ');
    let both = one;
    if (t(first2)) {
        const same = !t(last2) || t(last2).toLowerCase() === t(last).toLowerCase();
        both = same && t(first) ? `${t(first)} & ${t(first2)} ${t(last)}`.trim() : `${one} & ${t(first2)} ${same ? t(last) : t(last2)}`.trim();
    }
    for (const name of [both, one]) {
        const line = `${name} or Current Resident`;
        if (name && line.length <= 40) return line;
    }
    return 'Current Resident';
}

/**
 * Correct one owner: the name, which phones and emails to keep (or add), and
 * which phone and email go to Joby (Joby takes one of each; the other kept ones
 * go in the lead's note). A later trace keeps these choices.
 */
function EditOwner({ areaId, home, detail, onDone }: { areaId: string; home: Row; detail: Detail; onDone: () => void }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [first, setFirst] = useState(detail.first_name);
    const [last, setLast] = useState(detail.last_name);
    const [first2, setFirst2] = useState(detail.second_first_name);
    const [last2, setLast2] = useState(detail.second_last_name);
    const [phones, setPhones] = useState(detail.phones);
    const [emails, setEmails] = useState(detail.emails);
    const [jobyPhone, setJobyPhone] = useState(detail.joby_phone);
    const [jobyPhone2, setJobyPhone2] = useState(detail.joby_phone_2);
    const [jobyEmail, setJobyEmail] = useState(detail.joby_email);
    const [newPhone, setNewPhone] = useState('');
    const [newEmail, setNewEmail] = useState('');
    const [saving, setSaving] = useState(false);

    function save() {
        const extraPhone = newPhone.trim() ? [{ number: newPhone.trim(), type: 'added', keep: true }] : [];
        const extraEmail = newEmail.trim() ? [{ email: newEmail.trim(), keep: true }] : [];
        setSaving(true);
        router.patch(
            `/target-areas/${areaId}/owners/${home.parcel_id}`,
            {
                first_name: first,
                last_name: last,
                second_first_name: first2,
                second_last_name: last2,
                phones: [...phones, ...extraPhone],
                emails: [...emails, ...extraEmail],
                joby_phone: jobyPhone,
                joby_phone_2: jobyPhone2,
                joby_email: jobyEmail,
            },
            {
                preserveScroll: true,
                onSuccess: onDone,
                onFinish: () => setSaving(false),
            },
        );
    }

    const fmt = (n: string) => (n.length === 10 ? `(${n.slice(0, 3)}) ${n.slice(3, 6)}-${n.slice(6)}` : n);

    return (
        <div className="space-y-3 text-sm">
            <div className="flex flex-wrap gap-2">
                <label className="block">
                    <span className="text-xs text-slate-600">First name</span>
                    <input
                        value={first}
                        onChange={(e) => setFirst(e.target.value)}
                        maxLength={80}
                        className="mt-1 block rounded border border-slate-300 px-2 py-1"
                    />
                </label>
                <label className="block">
                    <span className="text-xs text-slate-600">Last name</span>
                    <input
                        value={last}
                        onChange={(e) => setLast(e.target.value)}
                        maxLength={80}
                        className="mt-1 block rounded border border-slate-300 px-2 py-1"
                    />
                </label>
                <label className="block">
                    <span className="text-xs text-slate-600">Second owner first name</span>
                    <input
                        value={first2}
                        onChange={(e) => setFirst2(e.target.value)}
                        maxLength={80}
                        placeholder="e.g. spouse"
                        className="mt-1 block rounded border border-slate-300 px-2 py-1"
                    />
                </label>
                <label className="block">
                    <span className="text-xs text-slate-600">Second owner last name</span>
                    <input
                        value={last2}
                        onChange={(e) => setLast2(e.target.value)}
                        maxLength={80}
                        placeholder="blank = same last name"
                        className="mt-1 block rounded border border-slate-300 px-2 py-1"
                    />
                </label>
            </div>
            <p className="text-xs text-slate-500">Postcard: {addressee(first, last, first2, last2)}</p>

            <div className="grid gap-3 md:grid-cols-2">
                <fieldset className="space-y-1">
                    <legend className="text-xs font-medium uppercase tracking-wide text-slate-500">Phones: keep, and the two for Joby</legend>
                    {phones.length === 0 && <p className="text-slate-500">No phones.</p>}
                    {phones.map((p, i) => (
                        <div key={p.number} className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                aria-label={`Keep ${p.number}`}
                                checked={p.keep}
                                onChange={() => setPhones(phones.map((x, j) => (j === i ? { ...x, keep: !x.keep } : x)))}
                            />
                            <span className={p.keep ? '' : 'text-slate-400 line-through'}>{fmt(p.number)}</span>
                            <span className="text-xs text-slate-500">{p.type}</span>
                            {(p.tags ?? []).map((t) => (
                                <span key={t.label} className={`whitespace-nowrap rounded px-1.5 py-0.5 text-xs ${TONE[t.tone]}`}>
                                    {t.label}
                                </span>
                            ))}
                            <label className="ml-auto flex items-center gap-1 text-xs">
                                <input
                                    type="radio"
                                    name={`jp-${home.parcel_id}`}
                                    disabled={!p.keep || p.do_not_call}
                                    checked={jobyPhone === p.number}
                                    onChange={() => {
                                        setJobyPhone(p.number);
                                        if (jobyPhone2 === p.number) setJobyPhone2(null);
                                    }}
                                />
                                Joby
                            </label>
                            <label className="flex items-center gap-1 text-xs">
                                <input
                                    type="radio"
                                    name={`jp2-${home.parcel_id}`}
                                    disabled={!p.keep || p.do_not_call || jobyPhone === p.number}
                                    checked={jobyPhone2 === p.number}
                                    onChange={() => setJobyPhone2(p.number)}
                                />
                                2nd
                            </label>
                        </div>
                    ))}
                    <input
                        value={newPhone}
                        onChange={(e) => setNewPhone(e.target.value)}
                        placeholder="Add a phone"
                        className="w-full rounded border border-slate-300 px-2 py-1"
                    />
                </fieldset>

                <fieldset className="space-y-1">
                    <legend className="text-xs font-medium uppercase tracking-wide text-slate-500">Emails: keep, and the one for Joby</legend>
                    {emails.length === 0 && <p className="text-slate-500">No emails.</p>}
                    {emails.map((e, i) => (
                        <div key={e.email} className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                aria-label={`Keep ${e.email}`}
                                checked={e.keep}
                                onChange={() => setEmails(emails.map((x, j) => (j === i ? { ...x, keep: !x.keep } : x)))}
                            />
                            <span className={e.keep ? 'break-all' : 'break-all text-slate-400 line-through'}>{e.email}</span>
                            {e.check && (
                                <span className={`whitespace-nowrap rounded px-1.5 py-0.5 text-xs ${TONE[e.check.tone]}`}>
                                    {e.check.label}
                                    {e.check.tone === 'bad' && !e.keep && ' (set aside)'}
                                </span>
                            )}
                            <label className="ml-auto flex items-center gap-1 text-xs">
                                <input
                                    type="radio"
                                    name={`je-${home.parcel_id}`}
                                    disabled={!e.keep}
                                    checked={jobyEmail === e.email}
                                    onChange={() => setJobyEmail(e.email)}
                                />
                                Joby
                            </label>
                        </div>
                    ))}
                    <input
                        value={newEmail}
                        onChange={(e) => setNewEmail(e.target.value)}
                        placeholder="Add an email"
                        className="w-full rounded border border-slate-300 px-2 py-1"
                    />
                </fieldset>
            </div>

            <p className="text-xs text-slate-500">
                Joby gets the phones marked Joby and 2nd and the email marked Joby; the other kept ones go in the lead's note. The lead's name is both
                owners, as on the postcard. A later trace keeps these choices.
            </p>
            {Object.keys(errors).length > 0 && <p className="text-red-700">{errors.owner ?? Object.values(errors)[0]}</p>}
            <div className="flex gap-2">
                <button onClick={save} disabled={saving} className="rounded bg-slate-900 px-3 py-1.5 text-white disabled:opacity-50">
                    {saving ? 'Saving…' : 'Save'}
                </button>
                <button onClick={onDone} className="rounded border border-slate-300 px-3 py-1.5">
                    Cancel
                </button>
            </div>
        </div>
    );
}
