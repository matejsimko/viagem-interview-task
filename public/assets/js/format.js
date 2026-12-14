// Formátování čísel a výměr po česku.

const num = new Intl.NumberFormat('cs-CZ');
const dec1 = new Intl.NumberFormat('cs-CZ', { maximumFractionDigits: 1 });
const dec2 = new Intl.NumberFormat('cs-CZ', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

export const formatNumber = (n) => num.format(n);

/** Výměra: do 1 ha v m², jinak v hektarech. */
export function formatArea(m2) {
    if (m2 == null) return '–';
    if (m2 < 10000) return `${num.format(m2)} m²`;
    return `${dec2.format(m2 / 10000)} ha`;
}

/** Velké plochy (území) v hektarech nebo km². */
export function formatBigArea(m2) {
    const ha = m2 / 10000;
    if (ha >= 10000) return `${dec1.format(ha / 100)} km²`;
    return `${num.format(Math.round(ha))} ha`;
}

export const formatPercent = (part, total) => (total > 0 ? `${dec1.format((part / total) * 100)} %` : '–');

/** Česká množná čísla: plural(3, ['parcela', 'parcely', 'parcel']) → "parcely". */
export function plural(n, [one, few, many]) {
    if (n === 1) return one;
    if (n >= 2 && n <= 4) return few;
    return many;
}

export function formatDate(iso) {
    if (!iso) return '–';
    const [y, m, d] = iso.slice(0, 10).split('-').map(Number);
    return `${d}. ${m}. ${y}`;
}

export function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
}
