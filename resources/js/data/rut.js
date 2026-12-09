/** RUT chileno: limpieza, validación del dígito verificador y formato 12.345.678-5. */
export function cleanRut(v) {
    return String(v || '').toUpperCase().replace(/[^0-9K]/g, '');
}

export function rutDv(body) {
    let sum = 0;
    let mul = 2;
    for (let i = body.length - 1; i >= 0; i--) {
        sum += Number(body[i]) * mul;
        mul = mul === 7 ? 2 : mul + 1;
    }
    const r = 11 - (sum % 11);
    return r === 11 ? '0' : r === 10 ? 'K' : String(r);
}

export function isValidRut(v) {
    const c = cleanRut(v);
    if (c.length < 2) return false;
    const body = c.slice(0, -1);
    if (!/^\d{1,8}$/.test(body)) return false;
    return rutDv(body) === c.slice(-1);
}

export function formatRut(v) {
    const c = cleanRut(v);
    if (c.length < 2) return String(v || '').trim();
    const body = c.slice(0, -1).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return `${body}-${c.slice(-1)}`;
}
