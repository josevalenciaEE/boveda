export class ApiError extends Error {
    constructor(message, status, data) {
        super(message);
        this.status = status;
        this.data = data;
    }
}

/** fetch JSON con CSRF de Laravel. Lanza ApiError con el mensaje del servidor. */
export async function api(url, { method = 'POST', body } = {}) {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const res = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    let data = {};
    try {
        data = await res.json();
    } catch {
        /* respuesta sin JSON */
    }
    if (!res.ok) {
        const firstError = data?.errors ? Object.values(data.errors)[0]?.[0] : null;
        const fallback = res.status === 419 ? 'La página expiró. Recárgala e intenta de nuevo.' : `Error inesperado (${res.status}).`;
        throw new ApiError(firstError || data?.message || fallback, res.status, data);
    }
    return data;
}
