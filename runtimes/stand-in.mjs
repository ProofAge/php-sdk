#!/usr/bin/env node
/**
 * A stand-in for the ProofAge API that the runtime targets call in CI. It checks every request
 * the way app/Support/Api/CanonicalRequest.php and VerifyHmacSignature do, with its own code on
 * node:crypto, never the SDK's, so a target whose crypto or multipart encoding goes wrong is
 * refused with 401 exactly as production would refuse it.
 *
 *   node runtimes/stand-in.mjs [port]     prints "listening <port>" once ready
 *
 * GET /__log lists what each request looked like (User-Agent, X-ProofAge-Sdk, verdict).
 */
import { createHash, createHmac, timingSafeEqual } from 'node:crypto';
import { createServer } from 'node:http';

export const API_KEY = 'pk_test_runtime_smoke';
export const SECRET_KEY = 'sk_test_runtime_smoke';
const TOLERANCE_SECONDS = 300;
const VERIFICATION_ID = '550e8400-e29b-41d4-a716-446655440000';

const log = [];
const uploads = new Map();

/** PHP rawurlencode (RFC 3986): encodeURIComponent plus the five characters it leaves alone. */
function rawUrlEncode(value) {
  return encodeURIComponent(value).replace(/[!'()*]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`);
}

function hmacHex(secret, message) {
  return createHmac('sha256', secret).update(message).digest('hex');
}

function sameHex(a, b) {
  return typeof a === 'string' && a.length === b.length && timingSafeEqual(Buffer.from(a), Buffer.from(b));
}

/** The legacy canonical string, then "{X-Timestamp}." in front of it, as the middleware builds it. */
async function canonicalRequest(method, url, headers, rawBody) {
  let canonical = method.toUpperCase() + url.pathname + (url.search ? url.search : '');
  const contentType = headers['content-type'] ?? '';
  if (contentType.startsWith('multipart/form-data')) {
    const form = await new Request('http://stand-in', { method, headers: { 'content-type': contentType }, body: rawBody }).formData();
    const fields = [];
    const fileHashes = [];
    for (const [key, value] of form.entries()) {
      if (typeof value === 'string') {
        fields.push([key, value]);
      } else {
        const bytes = new Uint8Array(await value.arrayBuffer());
        fileHashes.push(createHash('sha256').update(bytes).digest('hex'));
        uploads.set(url.pathname.split('/')[3], bytes);
      }
    }
    fields.sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));
    const query = fields.map(([k, v]) => `${rawUrlEncode(k)}=${rawUrlEncode(v)}`).join('&');
    canonical += `\n${query}\n${fileHashes.sort().join(',')}`;
  } else {
    canonical += rawBody.toString('utf8');
  }
  return canonical;
}

/** Why the request would be refused, or null when production would accept it. */
async function refusal(method, url, headers, rawBody) {
  if (headers['x-api-key'] !== API_KEY) return 'X-API-Key is not the public key';
  const timestamp = headers['x-timestamp'];
  if (!/^\d{1,12}$/.test(timestamp ?? '')) return 'X-Timestamp is missing or malformed';
  if (Math.abs(Math.floor(Date.now() / 1000) - Number(timestamp)) > TOLERANCE_SECONDS) return 'X-Timestamp is outside the window';
  const expected = hmacHex(SECRET_KEY, `${timestamp}.${await canonicalRequest(method, url, headers, rawBody)}`);
  if (!sameHex(headers['x-hmac-signature'], expected)) return 'X-HMAC-Signature does not match';
  if (method === 'POST' && url.pathname === '/v1/verifications' && !/^[0-9a-f-]{36}$/i.test(headers['idempotency-key'] ?? '')) {
    return 'Idempotency-Key missing on a create';
  }
  return null;
}

function json(res, status, body) {
  res.writeHead(status, { 'content-type': 'application/json', date: new Date().toUTCString() });
  res.end(body === null ? '' : JSON.stringify(body));
}

function verification(overrides = {}) {
  return { id: VERIFICATION_ID, status: 'created', external_id: 'runtime-smoke', created_at: new Date().toISOString(), ...overrides };
}

async function route(method, url, rawBody, res) {
  const path = url.pathname;
  if (method === 'POST' && path === '/v1/verifications') {
    const payload = JSON.parse(rawBody.toString('utf8'));
    return json(res, 201, verification({ external_id: payload.external_id, url: 'https://idv.proofage.net/q/AB12cd34Ef' }));
  }
  if (method === 'GET' && path === '/v1/verifications') return json(res, 200, { data: [verification()], next_cursor: null });
  if (method === 'GET' && path === `/v1/verifications/${VERIFICATION_ID}`) return json(res, 200, verification());
  if (method === 'GET' && path === '/v1/workspace') return json(res, 200, { id: 'ws_1', name: 'Runtime smoke', mode: 'test' });
  if (method === 'POST' && path === `/v1/verifications/${VERIFICATION_ID}/media`) return json(res, 200, null);
  if (method === 'GET' && path.startsWith(`/v1/verifications/${VERIFICATION_ID}/media/`)) {
    res.writeHead(200, { 'content-type': 'image/jpeg', date: new Date().toUTCString() });
    return res.end(uploads.get(VERIFICATION_ID) ?? new Uint8Array());
  }
  return json(res, 404, { error: { code: 'NOT_FOUND', message: `${method} ${path}` } });
}

const server = createServer(async (req, res) => {
  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  const rawBody = Buffer.concat(chunks);
  const url = new URL(req.url, 'http://stand-in');

  if (url.pathname === '/__log') return json(res, 200, log);

  try {
    const reason = await refusal(req.method, url, req.headers, rawBody);
    log.push({
      request: `${req.method} ${url.pathname}${url.search}`,
      userAgent: req.headers['user-agent'] ?? null,
      sdk: req.headers['x-proofage-sdk'] ?? null,
      refused: reason,
    });
    if (reason) {
      return json(res, 401, { message: reason, error: { code: 'INVALID_SIGNATURE', message: reason } });
    }
    return await route(req.method, url, rawBody, res);
  } catch (error) {
    log.push({ request: `${req.method} ${url.pathname}`, error: String(error) });
    return json(res, 500, { message: String(error) });
  }
});

server.listen(Number(process.argv[2] ?? 0), process.env.STAND_IN_HOST ?? '127.0.0.1', () => {
  console.log(`listening ${server.address().port}`);
});
