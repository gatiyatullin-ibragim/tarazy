// Chromium always resolves "localhost" to loopback, so inside the test container 127.0.0.1:8080 is forwarded
// to Caddy on the Compose network. The browser then uses the same origin as a developer's browser.
import net from 'node:net';

const [listenPort, host, port] = [8080, process.env.E2E_UPSTREAM ?? 'caddy', 80];
net.createServer((client) => {
    const upstream = net.connect(port, host);
    client.pipe(upstream).pipe(client);
    const close = () => { client.destroy(); upstream.destroy(); };
    client.on('error', close);
    upstream.on('error', close);
}).listen(listenPort, '127.0.0.1');
