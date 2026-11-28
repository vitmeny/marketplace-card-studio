import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

const source = await readFile(new URL('../public/assets/realtime.js', import.meta.url), 'utf8');
const { createRealtime } = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`);
globalThis.location = new URL('http://localhost:8080');
let socket;
globalThis.WebSocket = class extends EventTarget {
    constructor() { super(); socket = this; }
    send() {}
};

let refreshes = 0;
const update = createRealtime(() => { refreshes++; });
update({ studio: 'one', realtime: { port: 8081, ticket: 'test' }, operations: [] });
const emit = data => socket.dispatchEvent(new MessageEvent('message', { data: JSON.stringify({ studio: 'one', ...data }) }));
emit({ type: 'ready' });
emit({ type: 'operation', id: 5, revision: 3, status: 'completed' });
emit({ type: 'operation', id: 5, revision: 2, status: 'running' });
emit({ type: 'operation', id: 5, revision: 3, status: 'completed' });
emit({ type: 'operation', id: 6, revision: 1, status: 'queued' });
emit({ studio: 'two', type: 'operation', id: 6, revision: 2, status: 'running' });
assert.equal(refreshes, 3);
update({ studio: 'one', realtime: { port: 8081, ticket: 'test' }, operations: [{ id: 6, revision: 3 }] });
emit({ type: 'operation', id: 6, revision: 2, status: 'running' });
assert.equal(refreshes, 3);
for (const data of ['null', '42', '[]', '{bad', '{"type":"operation","studio":"one","id":5,"revision":"4"}']) {
    socket.dispatchEvent(new MessageEvent('message', { data }));
}
assert.equal(refreshes, 3);
emit({ type: 'operation', id: 6, revision: 4, status: 'completed' });
assert.equal(refreshes, 4);
console.log('Duplicate, late, malformed and cross-session signals ignored');
