import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let echo: Echo<'reverb'> | null = null;

/**
 * One WebSocket connection to Reverb, on the page's own origin (Caddy proxies /app/*), so CSP connect-src
 * 'self' covers it. Live updates only speed things up: pages also poll while a submission is unfinished.
 */
export function live(key: string): Echo<'reverb'> | null {
    if (key === '') {
        return null;
    }
    if (echo === null) {
        const secure = window.location.protocol === 'https:';
        const port = Number(window.location.port || (secure ? 443 : 80));
        echo = new Echo({
            broadcaster: 'reverb',
            Pusher,
            key,
            wsHost: window.location.hostname,
            wsPort: port,
            wssPort: port,
            forceTLS: secure,
            enabledTransports: secure ? ['wss'] : ['ws'],
            authEndpoint: '/broadcasting/auth',
        });
    }
    return echo;
}
