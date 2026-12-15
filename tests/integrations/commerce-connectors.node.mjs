import { test, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import { Readable } from 'node:stream';
import { shopifyRecoveryHandler } from '../../public/integrations/shopify-bridge.mjs';
import { verifyStoreWebhook, sendCommerceEvent } from '../../public/integrations/commerce-client.mjs';

const originalFetch = globalThis.fetch;
afterEach(() => { globalThis.fetch = originalFetch; });
const config = { shopDomain: 'test.myshopify.com', shopifySecret: 'fixture-shopify-secret', endpoint: 'https://crm.example.com/api/webhooks/commerce/store', secret: 'fixture-store-secret' };
async function deliver(topic, payload, secret = config.shopifySecret) {
  const raw = Buffer.from(JSON.stringify(payload));
  const req = Readable.from([raw]);
  req.method = 'POST';
  req.headers = { 'x-shopify-shop-domain': config.shopDomain, 'x-shopify-topic': topic, 'x-shopify-event-id': 'delivery-1', 'x-shopify-hmac-sha256': createHmac('sha256', secret).update(raw).digest('base64') };
  let status;
  await shopifyRecoveryHandler(config)(req, { writeHead(s) { status = s; }, end() {} });
  return status;
}
test('raw provider signatures cannot be reused after payload modification', () => {
  const raw = Buffer.from('{"id":1}'); const signature = createHmac('sha256', 'secret').update(raw).digest('base64');
  assert.equal(verifyStoreWebhook(raw, signature, 'secret'), true);
  assert.equal(verifyStoreWebhook(Buffer.from('{"id":2}'), signature, 'secret'), false);
});
test('paid Shopify events retain click attribution and cumulative refund minor units', async () => {
  let event;
  globalThis.fetch = async (_url, options) => { event = JSON.parse(options.body); assert.equal(options.redirect, 'error'); return Response.json({ accepted: true }); };
  assert.equal(await deliver('orders/paid', { id: 81, updated_at: '2026-12-15T10:00:00Z', total_price: '123.45', currency: 'INR', note_attributes: [{ name: 'cc_click', value: 'f1e2b3c4-0000-4000-8000-000000000001' }], refunds: [{ transactions: [{ kind: 'refund', status: 'success', amount: '20.00' }, { kind: 'refund', status: 'failure', amount: '10.00' }] }] }), 200);
  assert.equal(event.total, 12345); assert.equal(event.refunded_total, 2000); assert.equal(event.order_id, '81'); assert.equal(event.cart_id, 'order-81'); assert.equal(event.click_id, 'f1e2b3c4-0000-4000-8000-000000000001');
});
test('invalid signatures do not forward data', async () => {
  globalThis.fetch = () => { throw Error('Must not forward'); };
  assert.equal(await deliver('orders/paid', { id: 1 }, 'wrong'), 401);
});
test('custom client rejects a non-HTTPS endpoint', async () => {
  await assert.rejects(() => sendCommerceEvent({ endpoint: 'http://localhost/api', secret: 'secret', event: {} }), /HTTPS/);
});
