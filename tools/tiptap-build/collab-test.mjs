import * as Y from 'yjs';
import { WebsocketProvider } from 'y-websocket';
import ws from 'ws';

const url = process.argv[2] || 'ws://127.0.0.1:8083';
const room = process.argv[3] || 'doc-58';
const token = process.argv[4];
if (!token) {
  console.error('missing token');
  process.exit(2);
}

const timeout = (ms, label) => new Promise((_, reject) => setTimeout(() => reject(new Error('timeout:' + label)), ms));
const waitSync = (provider) => Promise.race([
  new Promise((resolve) => {
    if (provider.synced) return resolve();
    provider.once('sync', () => resolve());
  }),
  timeout(5000, 'sync'),
]);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const docA = new Y.Doc();
const docB = new Y.Doc();
const providerA = new WebsocketProvider(url, room, docA, { WebSocketPolyfill: ws, params: { token } });
const providerB = new WebsocketProvider(url, room, docB, { WebSocketPolyfill: ws, params: { token } });

try {
  await Promise.all([waitSync(providerA), waitSync(providerB)]);
  providerA.awareness.setLocalStateField('user', { name: '测试A', color: '#12715f' });
  providerB.awareness.setLocalStateField('user', { name: '测试B', color: '#2f6fb2' });
  await sleep(500);
  console.log('peers=' + providerA.awareness.getStates().size);

  const textA = docA.getText('content');
  docA.transact(() => textA.insert(0, '协同同步测试'));
  await sleep(800);
  console.log('textB=' + docB.getText('content').toString());

  docB.transact(() => docB.getText('content').insert(docB.getText('content').length, ' / 来自B'));
  await sleep(800);
  console.log('textA=' + docA.getText('content').toString());
  console.log('ok=' + (docA.getText('content').toString() === '协同同步测试 / 来自B'));
} finally {
  providerA.destroy();
  providerB.destroy();
  docA.destroy();
  docB.destroy();
}
