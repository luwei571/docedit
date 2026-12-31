/**
 * 文档协同 WebSocket 服务（本机）
 * - 校验 PHP 签发的一次性令牌：payload.sig，payload 含文档 ID、用户 ID、过期时间
 * - 每个文档一个 Yjs room，内存中同步，落盘到 storage/collab/*.bin 防重启丢状态
 * - 只监听 127.0.0.1，供 PHP 内置服务器和浏览器本机访问
 */

import fs from 'node:fs';
import path from 'node:path';
import http from 'node:http';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { WebSocketServer } from 'ws';
import * as Y from 'yjs';
import * as syncProtocol from 'y-protocols/sync';
import * as awarenessProtocol from 'y-protocols/awareness';
import * as encoding from 'lib0/encoding';
import * as decoding from 'lib0/decoding';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(__dirname, '..');
const STORAGE = path.join(ROOT, 'storage', 'collab');
const PORT = Number(process.env.COLLAB_PORT || 8083);
const DATA_DIR = process.env.DOCEDIT_DATA_DIR
  || (process.platform === 'win32'
    ? path.resolve(ROOT, '..', 'docedit-data')
    : '/var/lib/docedit-data');
const SECRET_FILE = path.join(DATA_DIR, 'collab-secret');

const MSG_SYNC = 0;
const MSG_AWARENESS = 1;
const ROOM_IDLE_MS = 30 * 60 * 1000;

function readSecret() {
  if (process.env.DOCEDIT_COLLAB_SECRET) {
    const v = String(process.env.DOCEDIT_COLLAB_SECRET).trim();
    if (/^[a-f0-9]{64}$/.test(v)) return v;
    throw new Error('DOCEDIT_COLLAB_SECRET 必须是 64 位十六进制字符串');
  }
  try {
    const v = fs.readFileSync(SECRET_FILE, 'utf8').trim();
    if (/^[a-f0-9]{64}$/.test(v)) return v;
  } catch (e) {
    console.error(`读取协同密钥失败 ${SECRET_FILE}:`, e.message);
  }
  throw new Error('没有找到协同密钥：请先运行 php tools/migrate.php 生成 ' + SECRET_FILE);
}

const SECRET = readSecret();
const GATE_URL = process.env.COLLAB_GATE_URL || 'http://127.0.0.1:8082/collab_gate.php';

/** 向 PHP 查这篇文档是否允许该用户连接、以及是否已被审阅锁定；失败时按拒绝处理（fail closed）。 */
function gateDoc(docId, userId, writable) {
  return new Promise((resolve) => {
    let target;
    try {
      target = new URL(GATE_URL);
      target.searchParams.set('doc', String(docId));
      target.searchParams.set('uid', String(userId));
      target.searchParams.set('w', writable ? '1' : '0');
    } catch {
      resolve(null);
      return;
    }
    let done = false;
    const finish = (value) => {
      if (done) return;
      done = true;
      resolve(value);
    };
    const req = http.request(target, {
      method: 'GET',
      headers: { 'X-Collab-Secret': SECRET },
      timeout: 2500,
    }, (res) => {
      let body = '';
      res.on('data', (chunk) => { body += chunk; if (body.length > 4096) req.destroy(); });
      res.on('end', () => {
        if (res.statusCode !== 200) { finish(null); return; }
        try {
          const data = JSON.parse(body);
          if (!data || data.ok !== true) { finish(null); return; }
          finish({
            allowed: data.allowed === true,
            locked: data.locked === true,
            role: String(data.role || 'none'),
          });
        } catch {
          finish(null);
        }
      });
    });
    req.on('error', () => finish(null));
    req.on('timeout', () => { req.destroy(); finish(null); });
    req.end();
  });
}

function b64url(buf) {
  return Buffer.from(buf).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}
function unb64url(str) {
  str = String(str).replace(/-/g, '+').replace(/_/g, '/');
  while (str.length % 4) str += '=';
  return Buffer.from(str, 'base64');
}

function verifyToken(token, room) {
  if (!token || typeof token !== 'string' || token.indexOf('.') < 0) return null;
  const [payload, sig] = token.split('.');
  const expect = b64url(crypto.createHmac('sha256', SECRET).update(payload).digest());
  const a = Buffer.from(sig || '');
  const b = Buffer.from(expect);
  if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) return null;
  try {
    const obj = JSON.parse(unb64url(payload).toString('utf8'));
    if (!obj || typeof obj.d !== 'number' || typeof obj.u !== 'number' || typeof obj.e !== 'number') return null;
    if (obj.u <= 0) return null;
    if (obj.w !== 0 && obj.w !== 1) return null;
    if (obj.h !== undefined && !/^[0-9a-f]{16}$/.test(String(obj.h))) return null;
    if (obj.e < Math.floor(Date.now() / 1000)) return null;
    if ('doc-' + obj.d !== room) return null;
    return obj;
  } catch {
    return null;
  }
}

class Room {
  constructor(name, dbHash = null) {
    this.name = name;
    this.dbHash = dbHash || null;
    this.conns = new Set();
    this.saveTimer = null;
    this.lastActive = Date.now();
    this.file = path.join(STORAGE, name.replace(/[^a-zA-Z0-9_-]/g, '_') + '.bin');
    this.metaFile = this.file + '.json';
    fs.mkdirSync(STORAGE, { recursive: true });

    this.buildDoc();
    this.loadDiskState();
  }

  touch() {
    this.lastActive = Date.now();
  }

  buildDoc() {
    this.doc = new Y.Doc();
    this.awareness = new awarenessProtocol.Awareness(this.doc);
    this.awareness.setLocalState(null);

    this.doc.on('update', (update) => {
      this.touch();
      this.broadcastUpdate(update);
      this.scheduleSave();
    });

    this.awareness.on('update', ({ added, updated, removed }) => {
      const changed = [...added, ...updated, ...removed];
      if (!changed.length) return;
      const enc = encoding.createEncoder();
      encoding.writeVarUint(enc, MSG_AWARENESS);
      encoding.writeVarUint8Array(enc, awarenessProtocol.encodeAwarenessUpdate(this.awareness, changed));
      this.broadcast(enc);
    });
  }

  readMeta() {
    if (!fs.existsSync(this.metaFile)) return null;
    try {
      const raw = JSON.parse(fs.readFileSync(this.metaFile, 'utf8'));
      return raw && typeof raw.hash === 'string' ? raw.hash : null;
    } catch {
      return null;
    }
  }

  loadDiskState() {
    if (!fs.existsSync(this.file)) return;
    const diskHash = this.readMeta();
    // 数据库哈希与快照哈希不一致时，数据库优先：丢掉旧房间，让客户端把库里的正文带进来。
    if (this.dbHash && diskHash !== this.dbHash) {
      console.warn(`[${this.name}] 落盘快照 ${diskHash || '(无元数据)'} 与数据库 ${this.dbHash} 不一致，丢弃旧快照`);
      this.removeDiskState();
      return;
    }
    try {
      Y.applyUpdate(this.doc, fs.readFileSync(this.file), 'disk');
      this.dbHash = diskHash || this.dbHash;
    } catch (e) {
      console.error(`[${this.name}] 读取落盘状态失败：`, e.message);
      this.removeDiskState();
    }
  }

  resetTo(dbHash) {
    if (this.doc) this.doc.destroy();
    if (this.awareness) this.awareness.destroy();
    this.dbHash = dbHash || null;
    this.removeDiskState();
    this.buildDoc();
    console.warn(`[${this.name}] 已重置为空房间，等待客户端带入数据库内容`);
  }

  removeDiskState() {
    for (const f of [this.file, this.metaFile, this.file + '.tmp', this.metaFile + '.tmp']) {
      try { if (fs.existsSync(f)) fs.unlinkSync(f); } catch (e) {
        console.error(`[${this.name}] 删除快照失败：`, e.message);
      }
    }
  }

  saveState() {
    try {
      const tmp = this.file + '.tmp';
      const metaTmp = this.metaFile + '.tmp';
      fs.writeFileSync(tmp, Y.encodeStateAsUpdate(this.doc));
      fs.renameSync(tmp, this.file);
      fs.writeFileSync(metaTmp, JSON.stringify({ hash: this.dbHash, savedAt: new Date().toISOString() }));
      fs.renameSync(metaTmp, this.metaFile);
    } catch (e) {
      console.error(`[${this.name}] 保存状态失败：`, e.message);
    }
  }

  scheduleSave() {
    this.touch();
    clearTimeout(this.saveTimer);
    this.saveTimer = setTimeout(() => {
      this.saveTimer = null;
      this.saveState();
    }, 800);
  }

  broadcast(encoder) {
    const buf = encoding.toUint8Array(encoder);
    for (const conn of this.conns) {
      if (conn.readyState === 1) conn.send(buf);
    }
  }

  broadcastUpdate(update) {
    const enc = encoding.createEncoder();
    encoding.writeVarUint(enc, MSG_SYNC);
    encoding.writeVarUint(enc, syncProtocol.messageYjsUpdate);
    encoding.writeVarUint8Array(enc, update);
    this.broadcast(enc);
  }

  add(conn, token) {
    this.conns.add(conn);
    this.touch();
    conn.on('close', () => {
      this.conns.delete(conn);
      this.touch();
    });

    const enc = encoding.createEncoder();
    encoding.writeVarUint(enc, MSG_SYNC);
    syncProtocol.writeSyncStep1(enc, this.doc);
    conn.send(encoding.toUint8Array(enc));

    const states = this.awareness.getStates();
    if (states.size > 0) {
      const aenc = encoding.createEncoder();
      encoding.writeVarUint(aenc, MSG_AWARENESS);
      encoding.writeVarUint8Array(aenc, awarenessProtocol.encodeAwarenessUpdate(this.awareness, [...states.keys()]));
      conn.send(encoding.toUint8Array(aenc));
    }

    conn.on('message', (data) => {
      this.touch();
      try {
        const decoder = decoding.createDecoder(new Uint8Array(data));
        const type = decoding.readVarUint(decoder);
        if (type === MSG_SYNC) {
          // 只读 token 可以收到房间更新，但不能提交同步/文档变更。
          if (token.w !== 1) return;
          const enc = encoding.createEncoder();
          encoding.writeVarUint(enc, MSG_SYNC);
          syncProtocol.readSyncMessage(decoder, enc, this.doc, conn);
          if (encoding.length(enc) > 1) conn.send(encoding.toUint8Array(enc));
        } else if (type === MSG_AWARENESS) {
          const update = decoding.readVarUint8Array(decoder);
          awarenessProtocol.applyAwarenessUpdate(this.awareness, update, conn);
        }
      } catch (e) {
        console.error(`[${this.name}] 处理消息失败：`, e.message);
      }
    });

    console.log(`[${this.name}] 用户 ${token.u} 已连接，当前 ${this.conns.size} 人，数据库哈希 ${this.dbHash || '-'}`);
  }
}

const rooms = new Map();
function getRoom(name, token) {
  const dbHash = token && typeof token.h === 'string' ? token.h : null;
  if (!rooms.has(name)) {
    rooms.set(name, new Room(name, dbHash));
  } else {
    const room = rooms.get(name);
    if (dbHash && room.dbHash !== dbHash) {
      if (room.conns.size === 0) {
        room.resetTo(dbHash);
      } else {
        // 已有人在线时以房间内 CRDT 状态为准；新数据库哈希只用于下一次落盘元数据。
        room.dbHash = dbHash;
      }
    }
  }
  return rooms.get(name);
}

/** 空闲房间回收：无人连接且 30 分钟没有更新时，落盘后释放内存。 */
function reapIdleRooms() {
  const now = Date.now();
  for (const [name, room] of rooms) {
    if (room.conns.size > 0 || now - room.lastActive < ROOM_IDLE_MS) continue;
    clearTimeout(room.saveTimer);
    if (room.saveTimer) {
      room.saveTimer = null;
      room.saveState();
    }
    rooms.delete(name);
    console.log(`[${name}] 空闲房间已回收，当前房间数 ${rooms.size}`);
  }
}

const server = http.createServer((req, res) => {
  if (req.url === '/health') {
    res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
    res.end(JSON.stringify({ ok: true, rooms: rooms.size, connections: [...rooms.values()].reduce((n, r) => n + r.conns.size, 0) }));
    return;
  }
  if (req.method === 'POST' && req.url === '/lock-room') {
    if (req.headers['x-collab-secret'] !== SECRET) {
      res.writeHead(403, { 'Content-Type': 'application/json; charset=utf-8' });
      res.end(JSON.stringify({ ok: false, error: 'forbidden' }));
      return;
    }
    let body = '';
    req.on('data', (chunk) => {
      body += chunk;
      if (body.length > 1024) req.destroy();
    });
    req.on('end', () => {
      let roomName = '';
      try { roomName = String(JSON.parse(body).room || ''); } catch {}
      if (!/^doc-\d+$/.test(roomName)) {
        res.writeHead(400, { 'Content-Type': 'application/json; charset=utf-8' });
        res.end(JSON.stringify({ ok: false, error: 'bad room' }));
        return;
      }
      const existing = rooms.get(roomName);
      let closed = 0;
      if (existing) {
        clearTimeout(existing.saveTimer);
        for (const conn of existing.conns) {
          try {
            if (conn.readyState === 1) {
              conn.close(1008, 'document approved');
              closed++;
            }
          } catch {}
        }
        existing.removeDiskState();
        rooms.delete(roomName);
      }
      // 已通过文档的房间被丢弃，下一次打开会从数据库正文重新建房间。
      res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
      res.end(JSON.stringify({ ok: true, room: roomName, closed, removed: !!existing }));
    });
    return;
  }
  if (req.method === 'POST' && req.url === '/reset-room') {
    if (req.headers['x-collab-secret'] !== SECRET) {
      res.writeHead(403, { 'Content-Type': 'application/json; charset=utf-8' });
      res.end(JSON.stringify({ ok: false, error: 'forbidden' }));
      return;
    }
    let body = '';
    req.on('data', (chunk) => {
      body += chunk;
      if (body.length > 1024) req.destroy();
    });
    req.on('end', () => {
      let roomName = '';
      try { roomName = String(JSON.parse(body).room || ''); } catch {}
      if (!/^doc-\d+$/.test(roomName)) {
        res.writeHead(400, { 'Content-Type': 'application/json; charset=utf-8' });
        res.end(JSON.stringify({ ok: false, error: 'bad room' }));
        return;
      }
      const existing = rooms.get(roomName);
      if (existing && existing.conns.size > 0) {
        res.writeHead(409, { 'Content-Type': 'application/json; charset=utf-8' });
        res.end(JSON.stringify({ ok: false, error: '有人正在协同，先让所有人关闭编辑器' }));
        return;
      }
      if (existing) {
        clearTimeout(existing.saveTimer);
        existing.removeDiskState();
        rooms.delete(roomName);
      } else {
        const f = path.join(STORAGE, roomName.replace(/[^a-zA-Z0-9_-]/g, '_') + '.bin');
        for (const p of [f, f + '.json', f + '.tmp', f + '.json.tmp']) {
          try { if (fs.existsSync(p)) fs.unlinkSync(p); } catch {}
        }
      }
      res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
      res.end(JSON.stringify({ ok: true, room: roomName, removed: !!existing }));
    });
    return;
  }
  res.writeHead(404, { 'Content-Type': 'text/plain; charset=utf-8' });
  res.end('collab server');
});

const wss = new WebSocketServer({ noServer: true, maxPayload: 2 * 1024 * 1024 });

server.on('upgrade', async (req, socket, head) => {
  let url;
  try {
    url = new URL(req.url, 'http://127.0.0.1');
  } catch {
    socket.destroy();
    return;
  }
  const roomName = decodeURIComponent(url.pathname.replace(/^\//, ''));
  if (!/^doc-\d+$/.test(roomName)) {
    socket.write('HTTP/1.1 400 Bad Request\r\n\r\n');
    socket.destroy();
    return;
  }
  const token = verifyToken(url.searchParams.get('token'), roomName);
  if (!token) {
    socket.write('HTTP/1.1 401 Unauthorized\r\n\r\n');
    socket.destroy();
    return;
  }
  // 审阅通过、或当前账号已被移除/降权时，旧令牌也不能继续写入。
  const gate = await gateDoc(token.d, token.u, token.w === 1);
  if (gate === null) {
    socket.write('HTTP/1.1 503 Service Unavailable\r\n\r\n');
    socket.destroy();
    return;
  }
  if (gate.locked) {
    socket.write('HTTP/1.1 423 Locked\r\n\r\n');
    socket.destroy();
    return;
  }
  if (!gate.allowed) {
    socket.write('HTTP/1.1 403 Forbidden\r\n\r\n');
    socket.destroy();
    return;
  }
  wss.handleUpgrade(req, socket, head, (ws) => {
    wss.emit('connection', ws, req, roomName, token);
  });
});

wss.on('connection', (ws, req, roomName, token) => {
  ws.isAlive = true;
  ws.on('pong', () => { ws.isAlive = true; });
  getRoom(roomName, token).add(ws, token);
});

setInterval(reapIdleRooms, 5 * 60 * 1000);

setInterval(() => {
  for (const ws of wss.clients) {
    if (ws.isAlive === false) {
      ws.terminate();
      continue;
    }
    ws.isAlive = false;
    ws.ping();
  }
}, 30000);

server.listen(PORT, '127.0.0.1', () => {
  console.log(`协同服务已启动：ws://127.0.0.1:${PORT}`);
});
