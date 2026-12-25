import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/** The user's time zone (profile setting, Asia/Almaty by default) and locale, for showing UTC times. */
export function useZone(): { zone: string; locale: string } {
    const { auth, locale } = usePage().props;
    return { zone: auth.user?.timezone ?? 'Asia/Almaty', locale };
}

export function formatDateTime(iso: string, locale: string, zone: string): string {
    return new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short', timeZone: zone }).format(new Date(iso));
}

/**
 * The server's clock: the page carries the server's "now"; the offset to the browser clock is measured once, so a
 * wrong clock on the participant's machine does not move the contest timer. Ticks every second.
 */
export function useServerNow(serverNow: string): number {
    // Measured once, when the page is first rendered: later prop reloads must not make the timer jump.
    const [offset] = useState(() => new Date(serverNow).getTime() - Date.now());
    const [now, setNow] = useState(() => Date.now() + offset);
    useEffect(() => {
        const timer = window.setInterval(() => { setNow(Date.now() + offset); }, 1000);
        return () => { window.clearInterval(timer); };
    }, [offset]);
    return now;
}

/** 1:02:03 or 12:03. */
export function formatDuration(ms: number): string {
    const s = Math.max(0, Math.floor(ms / 1000));
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const sec = s % 60;
    const two = (n: number) => String(n).padStart(2, '0');
    return h > 0 ? `${h}:${two(m)}:${two(sec)}` : `${two(m)}:${two(sec)}`;
}

function zoneOffset(at: Date, zone: string): number {
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-US', { timeZone: zone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' })
            .formatToParts(at)
            .map((p) => [p.type, p.value]),
    );
    const asUtc = Date.UTC(Number(parts.year), Number(parts.month) - 1, Number(parts.day), Number(parts.hour), Number(parts.minute), Number(parts.second));
    return asUtc - at.getTime();
}

/** "2026-12-25T14:00" read as wall-clock time in `zone` → UTC ISO string. */
export function zonedInputToIso(value: string, zone: string): string {
    const [date = '', time = '00:00'] = value.split('T');
    const [y, mo, d] = date.split('-').map(Number);
    const [h, mi] = time.split(':').map(Number);
    const wall = Date.UTC(y ?? 1970, (mo ?? 1) - 1, d ?? 1, h ?? 0, mi ?? 0);
    // Two passes settle the offset around daylight-saving changes.
    let utc = wall - zoneOffset(new Date(wall), zone);
    utc = wall - zoneOffset(new Date(utc), zone);
    return new Date(utc).toISOString();
}

/** UTC ISO string → "2026-12-25T14:00" in `zone`, for <input type="datetime-local">. */
export function isoToZonedInput(iso: string, zone: string): string {
    const shifted = new Date(new Date(iso).getTime() + zoneOffset(new Date(iso), zone));
    return shifted.toISOString().slice(0, 16);
}
