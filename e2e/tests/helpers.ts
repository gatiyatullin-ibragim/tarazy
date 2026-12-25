import AxeBuilder from '@axe-core/playwright';
import { createHmac } from 'node:crypto';
import { expect, type Page } from '@playwright/test';

/** axe with the WCAG 2.2 AA rule set (brief §10); the page must have no violations at all. */
export async function noAxeViolations(page: Page) {
    const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    expect(result.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

/** Full-page screenshot kept as a CI artifact (e2e/results/screens). */
export async function screen(page: Page, name: string) {
    await page.screenshot({ path: `results/screens/${name}.png`, fullPage: true });
}

/** RFC 6238 TOTP (SHA-1, 30 s, 6 digits), what an authenticator app computes from the shown secret. */
export function totp(base32Secret: string, at = Date.now()): string {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    for (const c of base32Secret.replace(/[\s=]/g, '').toUpperCase()) {
        const v = alphabet.indexOf(c);
        if (v < 0) throw new Error(`not base32: ${c}`);
        bits += v.toString(2).padStart(5, '0');
    }
    const key = Buffer.from(bits.match(/.{8}/g)?.map((b) => parseInt(b, 2)) ?? []);
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(at / 1000 / 30)));
    const mac = createHmac('sha1', key).update(counter).digest();
    const offset = mac[mac.length - 1] & 0x0f;
    const code = (mac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000;
    return code.toString().padStart(6, '0');
}

/** The newest message to $to in Mailpit (development mail catcher on the Compose network). */
export async function mailTo(to: string): Promise<string> {
    const base = process.env.E2E_MAILPIT ?? 'http://mailpit:8025';
    for (let i = 0; i < 30; i++) {
        const search = await fetch(`${base}/api/v1/search?query=${encodeURIComponent(`to:"${to}"`)}`);
        const found = (await search.json()) as { messages?: { ID: string }[] };
        const id = found.messages?.[0]?.ID;
        if (id) {
            const message = (await (await fetch(`${base}/api/v1/message/${id}`)).json()) as { Text: string };
            return message.Text;
        }
        await new Promise((r) => setTimeout(r, 500));
    }
    throw new Error(`no mail to ${to}`);
}
