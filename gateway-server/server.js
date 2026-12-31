'use strict';

const fs = require('fs');
const http = require('http');
const https = require('https');
const net = require('net');
const path = require('path');

const HTTP_TARGET = { host: '127.0.0.1', port: 8082 };
const WS_TARGET = { host: '127.0.0.1', port: 8083 };
const LISTEN_PORT = 8443;
const DATA_DIR = process.env.DOCEDIT_DATA_DIR
  || (process.platform === 'win32' ? 'C:/docedit-data' : '/var/lib/docedit-data');
const PFX = path.join(DATA_DIR, 'tls', 'localhost.pfx');
const PFX_PASS = process.env.DOCEDIT_TLS_PFX_PASS || '';

if (!fs.existsSync(PFX)) {
  console.error('缺少证书：' + PFX);
  process.exit(1);
}

const server = https.createServer({
  pfx: fs.readFileSync(PFX),
  passphrase: PFX_PASS,
  minVersion: 'TLSv1.2',
}, (req, res) => {
  const originalHost = req.headers.host || 'localhost:8443';
  const headers = {
    ...req.headers,
    host: '127.0.0.1:8082',
    'x-forwarded-proto': 'https',
    'x-forwarded-host': originalHost,
  };
  const upstream = http.request({
    host: HTTP_TARGET.host,
    port: HTTP_TARGET.port,
    method: req.method,
    path: req.url,
    headers,
  }, (up) => {
    const out = { ...up.headers };
    const cookies = out['set-cookie'];
    if (cookies) {
      out['set-cookie'] = cookies.map((c) => /;\s*Secure/i.test(c) ? c : c + '; Secure');
    }
    out['strict-transport-security'] = 'max-age=86400';
    res.writeHead(up.statusCode, out);
    up.pipe(res);
  });
  upstream.on('error', (e) => {
    res.writeHead(502, { 'Content-Type': 'text/plain; charset=utf-8' });
    res.end('上游 PHP 不可用：' + e.message);
  });
  req.pipe(upstream);
});

server.on('upgrade', (req, socket) => {
  let url;
  try {
    url = new URL(req.url, 'https://127.0.0.1');
  } catch {
    socket.destroy();
    return;
  }
  const m = url.pathname.match(/^\/collab\/(doc-\d+)$/);
  if (!m) {
    socket.write('HTTP/1.1 404 Not Found\r\n\r\n');
    socket.destroy();
    return;
  }

  const upstream = net.connect(WS_TARGET.port, WS_TARGET.host, () => {
    const lines = [`GET /${m[1]}${url.search} HTTP/1.1`];
    const raw = req.rawHeaders;
    for (let i = 0; i < raw.length; i += 2) {
      const k = raw[i];
      if (/^host$/i.test(k)) continue;
      lines.push(`${k}: ${raw[i + 1]}`);
    }
    lines.push('Host: 127.0.0.1:8083', '', '');
    upstream.write(lines.join('\r\n'));
    upstream.pipe(socket);
    socket.pipe(upstream);
  });
  upstream.on('error', () => socket.destroy());
  socket.on('error', () => upstream.destroy());
  socket.on('close', () => upstream.destroy());
});

server.listen(LISTEN_PORT, '127.0.0.1', () => {
  console.log('HTTPS 入口已启动：https://127.0.0.1:' + LISTEN_PORT + '/（协同 wss://127.0.0.1:' + LISTEN_PORT + '/collab）');
});
