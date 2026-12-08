import { randomUUID } from 'node:crypto';

const API_BASE = 'https://api.rentsun.org/api/v1';
const API_KEY = process.env.RENTSUN_API_KEY;
const SENDER = process.env.TRON_SENDER_ADDRESS;
const RECIPIENTS = (process.env.TRON_RECIPIENTS ?? '')
  .split(',')
  .map((s) => s.trim())
  .filter(Boolean);

if (!API_KEY || !SENDER) {
  throw new Error('Set RENTSUN_API_KEY and TRON_SENDER_ADDRESS');
}

function assertJsonResponse(res, bodyText) {
  const ct = (res.headers.get('content-type') ?? '').split(';', 1)[0].trim().toLowerCase();
  const subtype = ct.includes('/') ? ct.split('/', 2)[1] : '';
  if (subtype !== 'json' && !subtype.endsWith('+json')) {
    throw new Error(`Unexpected HTTP ${res.status} non-JSON response (${ct}): ${bodyText.slice(0, 200)}`);
  }
  return JSON.parse(bodyText);
}

async function requestJson(method, path, { body, idempotencyKey } = {}) {
  const headers = {
    Authorization: `Bearer ${API_KEY}`,
    Accept: 'application/json',
  };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (idempotencyKey) headers['Idempotency-Key'] = idempotencyKey;

  const res = await fetch(`${API_BASE}${path}`, {
    method,
    headers,
    body: body !== undefined ? JSON.stringify(body) : undefined,
    redirect: 'manual',
    signal: AbortSignal.timeout(15_000),
  });
  if (res.status >= 300 && res.status < 400) {
    throw new Error(`Unexpected redirect HTTP ${res.status} on ${path}`);
  }
  const text = await res.text();
  const parsed = assertJsonResponse(res, text);
  return { status: res.status, headers: res.headers, json: parsed };
}

function isRetryableSubmitError(errOrResp) {
  if (errOrResp instanceof Error) return true; // network/timeout before confirmed refusal
  const { status, json } = errOrResp;
  if (status === 429 || status >= 500) return true;
  if (status === 409 && json?.error?.code === 'request_in_progress') return true;
  return false; // permanent 4xx (401/402/403/422/409 price_exceeds_limit|idempotency_conflict)
}

async function sleepFromRetryAfter(headers, attempt) {
  const ra = headers?.get('retry-after');
  const parsed = ra && /^\d+$/.test(ra.trim()) ? Number(ra.trim()) : null;
  const seconds = parsed !== null ? Math.min(30, Math.max(1, parsed)) : Math.min(16, 2 ** attempt);
  await new Promise((r) => setTimeout(r, seconds * 1000));
}

async function sizeOrderChunks() {
  if (RECIPIENTS.length === 0) {
    return [Number(process.env.ENERGY_AMOUNT ?? 65000)];
  }
  const { status, json } = await requestJson('POST', '/estimate/batch', {
    body: { sender: SENDER, recipients: RECIPIENTS },
  });
  if (status !== 200) {
    throw new Error(`Batch estimate failed HTTP ${status}: ${JSON.stringify(json)}`);
  }
  console.log('Batch summary:', json.data);
  return json.data.recommended_energy_chunks;
}

async function rentChunk(energy) {
  const quote = await requestJson('GET', `/price?energy=${energy}&period=1H&address=${encodeURIComponent(SENDER)}`);
  if (quote.status !== 200) {
    throw new Error(`Quote failed HTTP ${quote.status}: ${JSON.stringify(quote.json)}`);
  }
  const totalSun = BigInt(quote.json.data.total_price);
  const maxPriceTrx = `${totalSun / 1_000_000n}.${String(totalSun % 1_000_000n).padStart(6, '0')}`;

  // Persist idempotencyKey and exact payload durably BEFORE sending POST /orders
  const idempotencyKey = `rentsun-${randomUUID()}`;
  const savedPayload = { address: SENDER, energy, period: '1H', max_price_trx: maxPriceTrx };

  let order;
  for (let attempt = 0; attempt < 5; attempt++) {
    try {
      const resp = await requestJson('POST', '/orders', { body: savedPayload, idempotencyKey });
      if (resp.status === 200 || resp.status === 202) {
        order = resp.json.data;
        break;
      }
      if (!isRetryableSubmitError(resp)) {
        throw new Error(`Permanent refusal HTTP ${resp.status}: ${JSON.stringify(resp.json)}`);
      }
      await sleepFromRetryAfter(resp.headers, attempt);
    } catch (err) {
      if (!isRetryableSubmitError(err) || attempt === 4) throw err;
      await sleepFromRetryAfter(null, attempt);
    }
  }

  for (let poll = 0; poll < 25; poll++) {
    const check = await requestJson('GET', `/orders/${encodeURIComponent(order.id)}`);
    if (check.status === 200) {
      const state = check.json.data.status;
      if (state === 'delivered' || state === 'released' || state === 'rejected') {
        return check.json.data;
      }
    }
    await new Promise((r) => setTimeout(r, 4000));
  }
  throw new Error(`Order ${order.id} still non-terminal; continue polling same ID`);
}

const chunks = await sizeOrderChunks();
if (chunks.length === 0) {
  console.log('Sender already has enough Energy; no order needed.');
} else {
  for (const chunkEnergy of chunks) {
    const finalOrder = await rentChunk(chunkEnergy);
    console.log('Terminal order:', finalOrder);
  }
}
