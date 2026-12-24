/** GET a JSON endpoint of this origin with the session cookie. Throws on any non-2xx answer. */
export async function getJson(url: string): Promise<unknown> {
    const res = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    if (!res.ok) {
        throw new Error(`${url}: HTTP ${res.status}`);
    }
    return res.json();
}
