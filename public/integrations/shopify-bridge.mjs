import { createServer } from "node:http";
import { createHash } from "node:crypto";
import { sendCommerceEvent, verifyStoreWebhook } from "./commerce-client.mjs";

/** Mount behind HTTPS. Secrets and shop domain are server configuration, never request input. */
export function shopifyRecoveryHandler({ shopDomain, shopifySecret, endpoint, secret }) {
  if (!/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/i.test(shopDomain))
    throw new Error("Use your permanent myshopify.com domain.");
  return async function handle(req, res) {
    const reply = (status) => {
      res.writeHead(status);
      res.end();
    };
    if (req.method !== "POST") return reply(405);
    if ((req.headers["x-shopify-shop-domain"] ?? "").toLowerCase() !== shopDomain.toLowerCase()) return reply(401);
    const chunks = [];
    let size = 0;
    try {
      for await (const chunk of req) {
        size += chunk.length;
        if (size > 131072) return reply(413);
        chunks.push(chunk);
      }
      const raw = Buffer.concat(chunks);
      if (!verifyStoreWebhook(raw, req.headers["x-shopify-hmac-sha256"], shopifySecret)) return reply(401);
      const topic = req.headers["x-shopify-topic"];
      const types = {
        "checkouts/create": "cart.updated",
        "checkouts/update": "cart.updated",
        "carts/create": "cart.updated",
        "carts/update": "cart.updated",
        "orders/create": "checkout.completed",
        "orders/paid": "order.paid",
        "orders/updated": "order.paid",
        "orders/cancelled": "cart.cancelled",
      };
      if (!types[topic]) return reply(204);
      const p = JSON.parse(raw.toString("utf8"));
      if (topic === "orders/updated" && !["paid", "partially_refunded", "refunded"].includes(p.financial_status)) return reply(204);
      // Shopify cart tokens must match the order's cart_token. Never substitute a checkout ID.
      const cartId = p.cart_token || (topic.startsWith("carts/") ? p.token : topic.startsWith("orders/") && p.id ? `order-${p.id}` : null);
      const stamp = p.updated_at || p.created_at;
      const delivery = req.headers["x-shopify-event-id"] || req.headers["x-shopify-webhook-id"];
      if (!cartId || !stamp || !delivery) return reply(422);
      const event = {
        event_id: createHash("sha256").update(`${topic}:${delivery}`).digest("hex"),
        type: types[topic],
        cart_id: String(cartId),
        occurred_at: new Date(stamp).toISOString(),
      };
      if (event.type === "cart.updated") {
        // This adapter deliberately accepts two-decimal currency checkout payloads only.
        const currency = p.currency;
        if (!["INR", "USD", "EUR", "GBP", "AUD", "CAD", "SGD", "AED", "SAR"].includes(currency)) return reply(422);
        const minor = (value) => {
          const text = String(value);
          if (!/^\d+(\.\d{1,2})?$/.test(text)) throw new Error("Invalid money");
          const [whole, fraction = ""] = text.split(".");
          const amount = Number(whole) * 100 + Number(fraction.padEnd(2, "0"));
          if (!Number.isSafeInteger(amount)) throw new Error("Amount too large");
          return amount;
        };
        const attributes = p.note_attributes || p.attributes || [];
        const consent = Array.isArray(attributes)
          ? attributes.find((a) => a.name === "creativeconnects_whatsapp_consent")?.value
          : attributes.creativeconnects_whatsapp_consent;
        const phone = p.phone || p.billing_address?.phone || p.shipping_address?.phone;
        // Cart topics may not yet have a phone, consent or checkout URL. Wait for checkout updates.
        if (!phone || !p.abandoned_checkout_url || !p.total_price || !p.line_items) return reply(204);
        event.phone = String(phone).replace(/[\s().-]/g, "");
        event.customer_name = p.billing_address?.first_name || p.shipping_address?.first_name || "";
        event.items = p.line_items.map((i) => ({ name: i.title, quantity: i.quantity, unit_price: minor(i.price) }));
        event.total = minor(p.total_price);
        event.currency = currency;
        event.checkout_url = p.abandoned_checkout_url;
        if (consent === "true" || consent === true) event.whatsapp_consent = true;
        else if (consent === "false" || consent === false) event.whatsapp_consent = false;
      }
      if (event.type === "order.paid") {
        const currency = p.currency;
        const minor = value => {
          const places = ["JPY", "KRW", "VND"].includes(currency) ? 0 : ["KWD", "BHD", "OMR", "JOD", "TND"].includes(currency) ? 3 : 2;
          const text = String(value);
          if (!/^\d+(\.\d+)?$/.test(text)) throw new Error("Invalid money");
          const [whole, fraction = ""] = text.split(".");
          if (fraction.length > places) throw new Error("Invalid precision");
          const amount = Number(whole) * 10 ** places + Number(fraction.padEnd(places, "0"));
          if (!Number.isSafeInteger(amount)) throw new Error("Amount too large");
          return amount;
        };
        event.order_id = String(p.id);
        event.currency = currency;
        event.total = minor(p.total_price);
        event.refunded_total = (p.refunds || []).flatMap(r => r.transactions || [])
          .filter(t => t.kind === "refund" && t.status === "success").reduce((sum, t) => sum + minor(t.amount), 0);
        const attributes = p.note_attributes || [];
        const click = attributes.find(a => a.name === "cc_click")?.value
          || new URL(p.landing_site || "/", `https://${shopDomain}`).searchParams.get("cc_click");
        if (click) event.click_id = click;
      }
      await sendCommerceEvent({ endpoint, secret, event });
      reply(200);
    } catch {
      reply(503);
    } // Shopify retries; payload and original event ID stay stable.
  };
}

// Example embedding in your existing server:
// createServer(shopifyRecoveryHandler(privateConfiguration)).listen(8080, '127.0.0.1');
export { createServer };
