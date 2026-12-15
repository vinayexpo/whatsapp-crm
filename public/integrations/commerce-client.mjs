import { createHmac, randomUUID, timingSafeEqual } from "node:crypto";

/** Server-side only. Persist each event body until acknowledged; reuse it on retry. */
export function commerceEvent(type, cart, eventId = randomUUID()) {
  return { ...cart, event_id: eventId, type, occurred_at: cart.occurred_at ?? new Date().toISOString() };
}

export async function sendCommerceEvent({ endpoint, secret, event }) {
  const url = new URL(endpoint);
  if (url.protocol !== "https:" || url.username || url.password)
    throw new Error("Use the HTTPS endpoint from Cart recovery.");
  const body = JSON.stringify(event);
  const timestamp = Math.floor(Date.now() / 1000).toString();
  const signature = createHmac("sha256", secret).update(`${timestamp}.${body}`).digest("hex");
  const response = await fetch(url, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-Commerce-Timestamp": timestamp,
      "X-Commerce-Signature": signature,
    },
    body,
    redirect: "error",
    signal: AbortSignal.timeout(15000),
  });
  if (!response.ok)
    throw new Error(`Commerce event rejected (${response.status}); retain the original event for inspection/retry.`);
  return response.json();
}

/** Verify ORIGINAL raw Shopify / WooCommerce bytes before parsing or transforming. */
export function verifyStoreWebhook(rawBody, signature, providerSecret) {
  const expected = createHmac("sha256", providerSecret).update(rawBody).digest();
  const supplied = Buffer.from(signature ?? "", "base64");
  return supplied.length === expected.length && timingSafeEqual(supplied, expected);
}
