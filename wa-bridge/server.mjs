import { createServer } from 'node:http';
import { existsSync, readFileSync } from 'node:fs';
import { mkdir, readdir, rm, stat } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { timingSafeEqual } from 'node:crypto';
import makeWASocket, {
  DisconnectReason,
  makeCacheableSignalKeyStore,
  useSqliteAuthState,
} from 'baileys';
import pino from 'pino';
import QRCode from 'qrcode';

const bridgeDir = path.resolve(process.env.WA_BRIDGE_DIR || path.dirname(fileURLToPath(import.meta.url)));
const accountsDir = path.join(bridgeDir, 'accounts');
const port = Number(process.env.WA_BRIDGE_PORT || 3210);
const maxJsonBytes = 15 * 1024 * 1024;
if (!Number.isInteger(port) || port < 1024 || port > 65535) throw new Error('Invalid WhatsApp bridge port.');
const logger = pino({ level: 'silent' });
const accounts = new Map();
let shuttingDown = false;

function log(event, accountId = '') {
  console.info(`[wa-bridge] ${event}${accountId ? ` account=${accountId}` : ''}`);
}

function readToken() {
  const tokenPath = path.join(bridgeDir, '.token');
  if (!existsSync(tokenPath)) throw new Error('Bridge token has not been provisioned.');
  const token = readFileSync(tokenPath, 'utf8').trim();
  if (!/^[a-f0-9]{64}$/i.test(token)) throw new Error('Bridge token file is invalid.');
  return token;
}

const bridgeToken = readToken();

function validAccountId(value) {
  return typeof value === 'string' && /^(system|dealer-[1-9]\d{0,9})$/.test(value);
}

function jsonResponse(response, status, payload) {
  const body = JSON.stringify(payload);
  response.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Content-Length': Buffer.byteLength(body),
    'Cache-Control': 'no-store',
    'X-Content-Type-Options': 'nosniff',
  });
  response.end(body);
}

function authorized(request) {
  const header = request.headers.authorization || '';
  const match = /^Bearer ([a-f0-9]{64})$/i.exec(header);
  if (!match) return false;
  const supplied = Buffer.from(match[1], 'hex');
  const expected = Buffer.from(bridgeToken, 'hex');
  return supplied.length === expected.length && timingSafeEqual(supplied, expected);
}

async function readJson(request) {
  const contentLength = Number(request.headers['content-length'] || 0);
  if (contentLength > maxJsonBytes) throw Object.assign(new Error('Request is too large.'), { status: 413 });
  const chunks = [];
  let length = 0;
  for await (const chunk of request) {
    length += chunk.length;
    if (length > maxJsonBytes) throw Object.assign(new Error('Request is too large.'), { status: 413 });
    chunks.push(chunk);
  }
  try {
    const data = JSON.parse(Buffer.concat(chunks).toString('utf8'));
    if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error();
    return data;
  } catch {
    throw Object.assign(new Error('A valid JSON request body is required.'), { status: 400 });
  }
}

function getAccount(accountId) {
  let account = accounts.get(accountId);
  if (!account) {
    account = {
      id: accountId,
      state: 'starting',
      qr: null,
      phone: '',
      error: '',
      socket: null,
      auth: null,
      startPromise: null,
      retryTimer: null,
    };
    accounts.set(accountId, account);
  }
  return account;
}

function safeAccountError(account, state, message) {
  account.state = state;
  account.qr = null;
  account.error = message;
  log(`state=${state}`, account.id);
}

async function handleConnectionUpdate(account, socket, update) {
  if (account.socket !== socket) return;
  if (update.qr) {
    account.state = 'connecting';
    account.qr = null;
    try {
      const qrImage = await QRCode.toDataURL(update.qr, { errorCorrectionLevel: 'M', margin: 2, width: 300 });
      if (account.socket === socket && account.state !== 'connected') {
        account.qr = qrImage;
        account.state = 'qr';
        account.error = '';
        log('state=qr_ready', account.id);
      }
    } catch {
      safeAccountError(account, 'error', 'The WhatsApp QR code could not be prepared.');
    }
  }
  if (update.connection === 'connecting' && account.state !== 'qr') {
    account.state = 'connecting';
    account.error = '';
  } else if (update.connection === 'open') {
    account.state = 'connected';
    account.qr = null;
    account.error = '';
    account.phone = String(socket.user?.id || '').split(':')[0].split('@')[0];
    log('state=connected', account.id);
  } else if (update.connection === 'close') {
    const statusCode = update.lastDisconnect?.error?.output?.statusCode;
    account.qr = null;
    if (statusCode === DisconnectReason.loggedOut) {
      safeAccountError(account, 'logged_out', 'WhatsApp logged out this linked device. Scan a new QR code to reconnect.');
    } else if (statusCode === DisconnectReason.connectionReplaced) {
      safeAccountError(account, 'disconnected', 'This WhatsApp session was replaced by another linked device.');
    } else {
      account.state = 'connecting';
      account.error = '';
      log('state=reconnecting', account.id);
    }
  }
}

function startAccount(accountId) {
  const account = getAccount(accountId);
  if (account.socket || account.startPromise || account.retryTimer || shuttingDown) return account;

  account.state = 'starting';
  account.error = '';
  account.startPromise = (async () => {
    const accountDir = path.join(accountsDir, accountId);
    await mkdir(accountDir, { recursive: true, mode: 0o700 });
    const auth = await useSqliteAuthState({
      dbPath: path.join(accountDir, 'session.sqlite'),
      driver: 'node:sqlite',
    });
    if (shuttingDown) {
      auth.close();
      return;
    }
    const socket = makeWASocket({
      auth: {
        creds: auth.state.creds,
        keys: makeCacheableSignalKeyStore(auth.state.keys, logger),
      },
      autoConnect: false,
      logger,
    });
    account.auth = auth;
    account.socket = socket;
    socket.ev.on('creds.update', () => {
      auth.saveCreds().catch(() => safeAccountError(account, 'error', 'WhatsApp session credentials could not be saved.'));
    });
    socket.ev.on('connection.update', update => {
      void handleConnectionUpdate(account, socket, update);
    });
    void socket.connect().catch(async () => {
      if (account.socket !== socket || account.state === 'logged_out') return;
      account.socket = null;
      safeAccountError(account, 'error', 'WhatsApp could not connect. The bridge will retry automatically.');
      try {
        await socket.destroy();
        auth.close();
      } catch {
        log('socket_cleanup_failed', account.id);
      }
      if (!shuttingDown) {
        account.retryTimer = setTimeout(() => {
          account.retryTimer = null;
          startAccount(accountId);
        }, 5000);
        account.retryTimer.unref();
      }
    });
  })().catch(error => {
    safeAccountError(
      account,
      'error',
      error?.code === 'ERR_SQLITE_ERROR'
        ? 'The WhatsApp session store could not be opened. Check private folder permissions and disk space.'
        : 'The WhatsApp account could not be initialized. Check the private bridge log.',
    );
    if (error?.code) log(`initialization_error=${String(error.code).replace(/[^A-Z0-9_]/gi, '')}`, account.id);
  }).finally(() => {
    account.startPromise = null;
  });
  return account;
}

function accountStatus(account) {
  return {
    state: account.state,
    connected: account.state === 'connected',
    phone: account.phone,
    qr: account.qr,
    error: account.error,
  };
}

function validPhone(phone) {
  return typeof phone === 'string' && /^\d{10,15}$/.test(phone);
}

function decodeBase64(value, maxBytes) {
  if (typeof value !== 'string' || value.length < 1 || value.length > Math.ceil(maxBytes * 4 / 3) + 8) return null;
  if (!/^(?:[A-Za-z0-9+/]{4})*(?:[A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$/.test(value)) return null;
  const buffer = Buffer.from(value, 'base64');
  return buffer.length > 0 && buffer.length <= maxBytes && buffer.toString('base64') === value ? buffer : null;
}

async function sendMessage(accountId, phone, message) {
  if (!validAccountId(accountId) || !validPhone(phone)) {
    return { status: 400, body: { error: 'A valid WhatsApp account and phone number are required.' } };
  }
  if (typeof message !== 'string' || message.trim() === '' || Buffer.byteLength(message, 'utf8') > 20000) {
    return { status: 400, body: { error: 'A non-empty message within the supported size is required.' } };
  }
  const account = startAccount(accountId);
  if (!account.socket || account.state !== 'connected') {
    return { status: 409, body: { error: 'WhatsApp account is not connected yet.', state: account.state } };
  }
  const sent = await account.socket.sendMessage(`${phone}@s.whatsapp.net`, { text: message });
  return { status: 200, body: { id: sent?.key?.id || '' } };
}

async function sendImage(accountId, phone, imageBase64, caption) {
  if (!validAccountId(accountId) || !validPhone(phone)) {
    return { status: 400, body: { error: 'A valid WhatsApp account and phone number are required.' } };
  }
  const image = decodeBase64(imageBase64, 1300000);
  if (!image || image.length < 8 || !image.subarray(0, 8).equals(Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]))) {
    return { status: 400, body: { error: 'A valid PNG image within the supported size is required.' } };
  }
  if (typeof caption !== 'string' || Buffer.byteLength(caption, 'utf8') > 20000) {
    return { status: 400, body: { error: 'The image caption is invalid or too large.' } };
  }
  const account = startAccount(accountId);
  if (!account.socket || account.state !== 'connected') {
    return { status: 409, body: { error: 'WhatsApp account is not connected yet.', state: account.state } };
  }
  const sent = await account.socket.sendMessage(`${phone}@s.whatsapp.net`, { image, caption });
  return { status: 200, body: { id: sent?.key?.id || '' } };
}

async function sendDocument(accountId, phone, documentBase64, fileName, caption) {
  if (!validAccountId(accountId) || !validPhone(phone)) {
    return { status: 400, body: { error: 'A valid WhatsApp account and phone number are required.' } };
  }
  const document = decodeBase64(documentBase64, 10 * 1024 * 1024);
  if (!document || document.subarray(0, 5).toString('ascii') !== '%PDF-') {
    return { status: 400, body: { error: 'A valid PDF document within the supported size is required.' } };
  }
  if (typeof fileName !== 'string' || !/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}\.pdf$/i.test(fileName)) {
    return { status: 400, body: { error: 'A valid PDF filename is required.' } };
  }
  if (typeof caption !== 'string' || Buffer.byteLength(caption, 'utf8') > 20000) {
    return { status: 400, body: { error: 'The document caption is invalid or too large.' } };
  }
  const account = startAccount(accountId);
  if (!account.socket || account.state !== 'connected') {
    return { status: 409, body: { error: 'WhatsApp account is not connected yet.', state: account.state } };
  }
  const sent = await account.socket.sendMessage(`${phone}@s.whatsapp.net`, {
    document,
    mimetype: 'application/pdf',
    fileName,
    caption,
  });
  return { status: 200, body: { id: sent?.key?.id || '' } };
}

async function reconnectAccount(accountId) {
  if (!validAccountId(accountId)) {
    return { status: 400, body: { error: 'A valid WhatsApp account is required.' } };
  }
  const account = getAccount(accountId);
  if (account.state !== 'logged_out' && account.state !== 'disconnected' && account.state !== 'error') {
    return { status: 409, body: { error: 'Reset is available only after the WhatsApp session has failed.', state: account.state } };
  }
  if (account.retryTimer) clearTimeout(account.retryTimer);
  account.retryTimer = null;
  const socket = account.socket;
  const auth = account.auth;
  account.socket = null;
  account.auth = null;
  try { await socket?.destroy(); } catch { log('socket_cleanup_failed', account.id); }
  try { auth?.close(); } catch { log('session_close_failed', account.id); }
  await rm(path.join(accountsDir, accountId), { recursive: true, force: true });
  account.qr = null;
  account.phone = '';
  account.error = '';
  account.state = 'starting';
  startAccount(accountId);
  return { status: 202, body: { state: account.state } };
}

async function handleRequest(request, response) {
  if (!authorized(request)) {
    jsonResponse(response, 401, { error: 'Bridge authentication failed.' });
    return;
  }
  const url = new URL(request.url || '/', 'http://127.0.0.1');
  if (request.method === 'GET' && url.pathname === '/health') {
    jsonResponse(response, 200, { state: 'ready' });
    return;
  }
  if (request.method === 'GET' && url.pathname === '/status') {
    const accountId = url.searchParams.get('account') || 'system';
    if (!validAccountId(accountId)) {
      jsonResponse(response, 400, { error: 'Invalid WhatsApp account.' });
      return;
    }
    jsonResponse(response, 200, accountStatus(startAccount(accountId)));
    return;
  }
  if (request.method === 'POST' && url.pathname === '/reconnect') {
    const body = await readJson(request);
    const result = await reconnectAccount(body.account);
    jsonResponse(response, result.status, result.body);
    return;
  }
  if (request.method !== 'POST' || !['/send', '/send-image', '/send-document'].includes(url.pathname)) {
    jsonResponse(response, 404, { error: 'Not found.' });
    return;
  }
  const body = await readJson(request);
  let result;
  if (url.pathname === '/send') {
    result = await sendMessage(body.account, body.phone, body.text);
  } else if (url.pathname === '/send-image') {
    result = await sendImage(body.account, body.phone, body.image, body.caption);
  } else {
    result = await sendDocument(body.account, body.phone, body.document, body.fileName, body.caption);
  }
  jsonResponse(response, result.status, result.body);
}

const server = createServer((request, response) => {
  void handleRequest(request, response).catch(error => {
    if (!response.headersSent) {
      const status = Number.isInteger(error?.status) ? error.status : 502;
      jsonResponse(response, status, {
        error: status === 502 ? 'The WhatsApp operation could not be completed.' : error.message,
      });
    } else {
      response.destroy();
    }
    if (error?.code) log(`request_error=${String(error.code).replace(/[^A-Z0-9_]/gi, '')}`);
  });
});

server.on('error', error => {
  if (error.code === 'EADDRINUSE') {
    console.error('[wa-bridge] Port 3210 is already in use; the bridge will not start a second instance.');
  } else {
    console.error('[wa-bridge] The HTTP listener could not start.');
  }
  process.exitCode = 1;
});

server.listen(port, '127.0.0.1', async () => {
  log(`listening port=${port}`);
  await mkdir(accountsDir, { recursive: true, mode: 0o700 });
  try {
    for (const entry of await readdir(accountsDir, { withFileTypes: true })) {
      if (!entry.isDirectory() || !validAccountId(entry.name)) continue;
      const sessionFile = path.join(accountsDir, entry.name, 'session.sqlite');
      if ((await stat(sessionFile).catch(() => null))?.isFile()) startAccount(entry.name);
    }
  } catch {
    log('saved_sessions_could_not_be_loaded');
  }
});

async function shutdown() {
  if (shuttingDown) return;
  shuttingDown = true;
  server.close();
  for (const account of accounts.values()) {
    if (account.retryTimer) clearTimeout(account.retryTimer);
    try {
      await account.socket?.destroy();
      account.auth?.close();
    } catch {
      log('shutdown_cleanup_failed', account.id);
    }
  }
  process.exit(0);
}

process.once('SIGINT', shutdown);
process.once('SIGTERM', shutdown);
