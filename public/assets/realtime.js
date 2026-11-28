export function createRealtime(refresh) {
    let socket;
    let latest;
    let connectedStudio;
    let retry;
    let delay = 1000;
    const revisions = new Map();

    function connect() {
        if (!latest?.realtime || socket) return;
        const { port, url, ticket } = latest.realtime;
        const endpoint = new URL(url ?? '/events', location.href);
        if (!url) {
            endpoint.protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';
            endpoint.port = port;
        }
        connectedStudio = latest.studio;
        const client = new WebSocket(endpoint);
        socket = client;
        client.addEventListener('open', () => client.send(JSON.stringify({ ticket })));
        client.addEventListener('message', event => {
            if (client !== socket) return;
            let signal;
            try { signal = JSON.parse(event.data); } catch { return; }
            if (signal?.studio !== latest.studio) return;
            if (signal.type === 'ready') {
                delay = 1000;
                refresh();
                return;
            }
            const operation = latest.operations.find(item => item.id === signal.id);
            const known = Math.max(revisions.get(signal.id) ?? 0, operation?.revision ?? 0);
            if (signal.type !== 'operation' || !Number.isSafeInteger(signal.id) || !Number.isSafeInteger(signal.revision) || signal.revision <= known) return;
            revisions.set(signal.id, signal.revision);
            refresh();
        });
        client.addEventListener('close', () => {
            if (client !== socket) return;
            socket = null;
            const wait = delay;
            delay = Math.min(delay * 2, 12_000);
            retry = setTimeout(async () => {
                retry = null;
                await refresh();
                connect();
            }, wait);
            refresh();
        });
    }

    return function update(snapshot) {
        latest = snapshot;
        if (socket && (snapshot.studio !== connectedStudio || !snapshot.realtime)) {
            const old = socket;
            socket = null;
            old.close();
            revisions.clear();
        }
        if (!retry) connect();
    };
}
