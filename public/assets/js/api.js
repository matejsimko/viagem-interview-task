// Tenká vrstva nad PHP API s jednoduchou cache v paměti.

const cache = new Map();

async function getJson(url, { cached = true, signal } = {}) {
    if (cached && cache.has(url)) return cache.get(url);
    const promise = fetch(url, { signal }).then(async (response) => {
        if (!response.ok) {
            const body = await response.json().catch(() => ({}));
            throw new Error(body.error || `HTTP ${response.status}`);
        }
        return response.json();
    });
    if (cached) {
        cache.set(url, promise);
        promise.catch(() => cache.delete(url));
    }
    return promise;
}

export const api = {
    meta: () => getJson('/api/meta'),
    parcel: (id) => getJson(`/api/parcely/${encodeURIComponent(id)}`),
    parcels: (ids) => getJson(`/api/parcely?ids=${ids.join(',')}`, { cached: false }),
    search: (q, signal) => getJson(`/api/hledat?q=${encodeURIComponent(q)}`, { cached: true, signal }),
    district: () => getJson('/api/okres'),
    area: (kod) => getJson(`/api/ku/${encodeURIComponent(kod)}`),
    exportUrl: (ids, format) => `/api/export?format=${format}&ids=${ids.join(',')}`,
};
