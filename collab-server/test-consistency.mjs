import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import WebSocket from 'ws';

const SECRET = '783286ab62ec5e470e7e4221747c20c43b4d842fc6fc47ea80f6f498b0239766';
const ROOM = 'doc-999';
const HASH = 'aaaaaaaaaaaaaaaa';
const b64 = (buf) => Buffer.from(buf).toString('base64url');
const token = (() => {
  const payload = b64(JSON.stringify({ d: 999, u: 1, w: 1, e: Math.floor(Date.now() / 1000) + 120, h: HASH }));
  const sig = b64(crypto.createHmac('sha256', SECRET).update(payload).digest());
  return payload + '.' + sig;
})();

const file = path.join(process.cwd(), '..', 'storage', 'collab', ROOM + '.bin');
const meta = file + '.json';
fs.mkdirSync(path.dirname(file), { recursive: true });
fs.writeFileSync(file, 'fake');
fs.writeFileSync(meta, JSON.stringify({ hash: 'bbbbbbbbbbbbbbbb' }));

const WS_BASE = process.env.COLLAB_WS_BASE || 'ws://127.0.0.1:8083';
const ws = new WebSocket(WS_BASE + '/' + ROOM + '?token=' + encodeURIComponent(token), { rejectUnauthorized: false });

const postReset = async () => {
  const r = await fetch('http://127.0.0.1:8083/reset-room', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Collab-Secret': SECRET },
    body: JSON.stringify({ room: ROOM }),
  });
  return { status: r.status, body: await r.json() };
};

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

ws.on('open', async () => {
  await sleep(250);
  const busy = await postReset();
  console.log('active_reset_status=' + busy.status + ' ok=' + busy.body.ok);
  if (busy.status !== 409) process.exitCode = 1;
  ws.close();
  await sleep(350);
  const clean = await postReset();
  console.log('idle_reset_status=' + clean.status + ' removed=' + clean.body.removed);
  console.log('files_removed=' + (!fs.existsSync(file) && !fs.existsSync(meta)));
});

ws.on('unexpected-response', (_req, res) => {
  console.error('upgrade_failed=' + res.statusCode);
  process.exitCode = 1;
});
ws.on('error', (e) => {
  console.error('ws_error=' + e.message);
  process.exitCode = 1;
});
