import test from "node:test";
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { Readable } from "node:stream";
import { commerceEvent, sendCommerceEvent, verifyStoreWebhook } from "../../public/integrations/commerce-client.mjs";
import { shopifyRecoveryHandler } from "../../public/integrations/shopify-bridge.mjs";

test("signs the exact JSON bytes and preserves caller event identity on retry", async () => {
  const fetch = globalThis.fetch;
  const calls = [];
  globalThis.fetch = async (url, options) => {
    calls.push(options);
    return { ok: true, json: async () => ({ accepted: true }) };
  };
  try {
    const event = commerceEvent("cart.updated", { cart_id: "cart-1" }, "event-1");
    for (let i = 0; i < 2; i++)
      await sendCommerceEvent({
        endpoint: "https://app.example.com/api/webhooks/commerce/store",
        secret: "test",
        event,
      });
    assert.equal(calls[0].body, calls[1].body);
    for (const c of calls)
      assert.equal(
        c.headers["X-Commerce-Signature"],
        createHmac("sha256", "test")
          .update(c.headers["X-Commerce-Timestamp"] + "." + c.body)
          .digest("hex"),
      );
    await assert.rejects(() =>
      sendCommerceEvent({ endpoint: "http://app.example.com/webhook", secret: "test", event }),
    );
  } finally {
    globalThis.fetch = fetch;
  }
});

test("validates raw provider signatures without accepting mutated bytes", () => {
  const raw = Buffer.from('{"cart_id":"1"}');
  const signature = createHmac("sha256", "shop-secret").update(raw).digest("base64");
  assert.equal(verifyStoreWebhook(raw, signature, "shop-secret"), true);
  assert.equal(verifyStoreWebhook(Buffer.from('{"cart_id": "1"}'), signature, "shop-secret"), false);
  assert.equal(verifyStoreWebhook(raw, "invalid", "shop-secret"), false);
});

test("Shopify bridge verifies origin and maps checkout and order to the same cart", async () => {
  const fetch = globalThis.fetch;
  const events = [];
  globalThis.fetch = async (url, o) => {
    events.push(JSON.parse(o.body));
    return { ok: true, json: async () => ({ accepted: true }) };
  };
  const handler = shopifyRecoveryHandler({
    shopDomain: "test.myshopify.com",
    shopifySecret: "shop-secret",
    endpoint: "https://app.example.com/api/webhooks/commerce/store",
    secret: "commerce-secret",
  });
  const payload = {
    cart_token: "cart-1",
    updated_at: "2026-11-29T10:00:00Z",
    phone: "+919876543210",
    currency: "INR",
    abandoned_checkout_url: "https://shop.example.com/checkout",
    total_price: "1299.50",
    line_items: [{ title: "Shirt", quantity: 1, price: "1299.50" }],
    note_attributes: [{ name: "creativeconnects_whatsapp_consent", value: "true" }],
  };
  async function deliver(topic, p = payload, signatureSecret = "shop-secret") {
    const raw = Buffer.from(JSON.stringify(p));
    const req = Readable.from([raw]);
    req.method = "POST";
    req.headers = {
      "x-shopify-shop-domain": "test.myshopify.com",
      "x-shopify-topic": topic,
      "x-shopify-event-id": "event-1",
      "x-shopify-hmac-sha256": createHmac("sha256", signatureSecret).update(raw).digest("base64"),
    };
    const res = {
      status: null,
      writeHead(s) {
        this.status = s;
      },
      end() {},
    };
    await handler(req, res);
    return res.status;
  }
  try {
    assert.equal(await deliver("checkouts/update", payload, "wrong"), 401);
    assert.equal(events.length, 0);
    assert.equal(await deliver("checkouts/update"), 200);
    assert.equal(events[0].total, 129950);
    assert.equal(events[0].whatsapp_consent, true);
    assert.equal(await deliver("orders/create"), 200);
    assert.equal(events[1].type, "checkout.completed");
    assert.equal(events[1].cart_id, events[0].cart_id);
    assert.notEqual(events[0].event_id, events[1].event_id);
    assert.equal(await deliver("checkouts/update", { ...payload, cart_token: undefined }), 422);
  } finally {
    globalThis.fetch = fetch;
  }
});
