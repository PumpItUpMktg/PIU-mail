type Params = Record<string, string | number | boolean | null | undefined>;

export class HttpError extends Error {
    constructor(
        public status: number,
        message: string,
    ) {
        super(message);
    }
}

/** GET JSON from the app's session-authenticated /api endpoints. */
export async function getJson<T>(url: string, params: Params = {}, signal?: AbortSignal): Promise<T> {
    const qs = new URLSearchParams();
    for (const [k, v] of Object.entries(params)) {
        if (v === null || v === undefined || v === '') continue;
        qs.set(k, typeof v === 'boolean' ? (v ? '1' : '0') : String(v));
    }
    const query = qs.toString();
    const res = await fetch(query ? `${url}?${query}` : url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal,
    });
    const body = await res.json().catch(() => ({}));
    if (!res.ok) {
        const errors = body?.errors as Record<string, string[]> | undefined;
        const first = errors ? Object.values(errors)[0]?.[0] : undefined;
        throw new HttpError(res.status, first ?? body?.message ?? `Request failed (${res.status})`);
    }
    return body as T;
}

export const money = (n: number | null | undefined) => (n == null ? '—' : `$${Math.round(n).toLocaleString()}`);
