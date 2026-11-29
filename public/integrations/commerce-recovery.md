# Connect ecommerce cart recovery

Recovery supports native WhatsApp order sessions and signed cart events from Shopify, WooCommerce and custom websites. Store connections are server integrations, not automatically installed Shopify apps. No access token or signing secret belongs in storefront JavaScript.

## Merchant setup

1. Connect WhatsApp and select its account in Commerce setup.
2. Create a **marketing** template on that account, for example: `You left items in your cart. {{1}} Reply STOP to opt out.` Wait for approval. This version accepts a body with exactly one positional variable and an optional footer, without media or buttons.
3. In Cart recovery, add the store and its exact checkout domain. Save the displayed endpoint and secret in your server's private configuration. The secret is displayed once. Rotation invalidates the old secret.
4. Implement the events below. Send a test cart using your own test phone, then verify it appears. No messages send while recovery is off.
5. Select the template, delay and sending hours, then enable recovery. Provider messaging charges and account eligibility apply.

## Contract

POST the JSON body to the generated `/api/webhooks/commerce/{store_uuid}` endpoint with:

- `Content-Type: application/json`
- `X-Commerce-Timestamp`: current Unix time in seconds (within five minutes)
- `X-Commerce-Signature`: lowercase hex HMAC-SHA256 of `timestamp + "." + rawBody`, using the store secret

```json
{
  "event_id": "stable-unique-event-id",
  "type": "cart.updated",
  "cart_id": "stable-cart-id-used-on-the-order-too",
  "occurred_at": "2026-11-29T10:00:00Z",
  "phone": "+919876543210",
  "customer_name": "Test Customer",
  "items": [{"name": "Cotton shirt", "quantity": 1, "unit_price": 129900}],
  "total": 129900,
  "currency": "INR",
  "checkout_url": "https://shop.example.com/checkout?cart=private-restore-token",
  "whatsapp_consent": true
}
```

Amounts are integer minor units, not floating-point rupees. Phone numbers must include `+` and a country code. Checkout links must be HTTPS on the registered domain (without a custom port). Keep private restore links out of logs. Maximum request size: 128 KiB; maximum 100 cart lines.

Types: `cart.updated`, `checkout.completed`, `order.paid`, `cart.cancelled`, `consent.revoked`. Completion, payment and cancellation need only the event ID, cart ID, type and timestamp. Send completion **as soon as an order is created**, before waiting for payment. This prevents confusing an unpaid order with an abandoned cart. Send payment too for reconciliation. Revocation requires the cart ID and suppresses reminders. New consent events do not override a previous opt-out; handle any customer re-subscription through a separate consent review process.

Reuse the same event ID and unchanged JSON on retry, with a fresh signing timestamp. Duplicate bodies return success; reuse of an ID with different content returns 409. Cart updates older than the recorded activity are ignored. Completed carts cannot reopen. A new shopping session needs a new cart ID. Retry 429/5xx with bounded backoff. Inspect 401 (signature/time), 404 (disconnected store), 409 (ID collision), 413 (size), 422 (validation) rather than retrying indefinitely. Delivery order alone is not sufficient: preserve original activity timestamps.

Use a durable server outbox: write the event alongside your order transaction, then deliver it asynchronously. Failed payment/completion events must alert an operator. Do not activate recovery until completion events have been tested, including delayed/retried delivery.

## Custom website example (Node.js 20+)

Download `commerce-client.mjs` from this page's neighboring link and import it in your backend:

```js
import { commerceEvent, sendCommerceEvent } from './commerce-client.mjs';
// Called by your trusted checkout service after validating customer input.
// Persist this event in an outbox before delivery; use the same event on retry.
const event = commerceEvent('cart.updated', {
  cart_id: cart.id,
  phone: customer.e164Phone,
  items: cart.items.map(i => ({ name: i.name, quantity: i.quantity, unit_price: i.priceMinor })),
  total: cart.totalMinor,
  currency: cart.currency,
  checkout_url: await createPrivateRestoreUrl(cart),
  whatsapp_consent: customer.explicitCartReminderConsent === true,
});
await sendCommerceEvent({ endpoint: privateConfig.endpoint, secret: privateConfig.secret, event });
```

Create your own signed/random private restore link. Restore using current product prices, stock and shipping rules; never trust cached client prices. Do not restore or expose somebody else's address/payment details. On purchase, submit `checkout.completed` with this **same cart ID**. Submit `consent.revoked` when consent is withdrawn.

## WooCommerce

Download `creative-connects-recovery.php`, place it in `wp-content/plugins/creative-connects-recovery/`, and activate it. Configure the endpoint and secret under **WooCommerce → Creative Connects**. The included connector supports the classic WooCommerce checkout. It captures the billing phone and an unchecked-by-default cart-reminder consent checkbox during checkout review, sends cart updates through Action Scheduler, and sends completion when the order is created. Restore links last seven days and rebuild the cart with current WooCommerce prices and availability.

WooCommerce Checkout Blocks and custom/headless checkouts require your own server adapter using the contract above. Standard WooCommerce order webhooks alone do not collect anonymous cart state or consent. Do not enable recovery until your actual checkout and completion flow have been verified.

## Shopify

A Shopify server app/middleware must validate `X-Shopify-Hmac-Sha256` against the **original raw bytes** using its Shopify secret before forwarding anything. The Node client includes `verifyStoreWebhook` for this. Do not use the Creative Connects secret as a replacement for Shopify's own signature verification.

The downloadable `shopify-bridge.mjs` exports a Node HTTP handler. Download it alongside `commerce-client.mjs`, mount it behind HTTPS in your server app, and pass private configuration `{shopDomain, shopifySecret, endpoint, secret}`. It checks the permanent myshopify.com domain and raw-body signature, maps supported checkout/cart/order events, and reads the cart attribute `creativeconnects_whatsapp_consent` only when explicitly `true` or `false`. It handles two-decimal currencies including INR. Missing cart-token mappings return 422; missing checkout contact/link fields wait for a later checkout update. It does not install subscriptions or request scopes for your shop. Test available payload fields before enabling recovery.

Subscribe to the checkout/cart and order topics available to your app and plan, with the necessary scopes and protected customer-data access. Collect a phone number and explicit cart-reminder consent in an approved storefront/checkout integration. Never assume email newsletter consent or a phone number alone is cart-reminder consent.

Normalize cart/checkout events into the contract above. Use a stable cart identifier available on both checkout and order payloads, and test the mapping with real shop events; provider cart IDs and checkout tokens are not interchangeable. Store a mapping in your app if needed. Forward order creation/payment/cancellation as `checkout.completed`/`order.paid`/`cart.cancelled`. Build a valid restore URL on the exact registered storefront domain. Shopify event IDs can be namespaced into `event_id`; do not infer consent or checkout URLs from missing fields. Replay duplicate deliveries using the same normalized event, and preserve Shopify's original activity time.

## Recovery rules and limits

- Native WhatsApp carts are visible only after the customer sends/edits the cart in this application. Unsent device-local carts cannot be tracked.
- Native customers explicitly choose **Enable reminders**, then reply **RESUME CART** to review their current cart. Order creation rechecks stock/prices before payment.
- A consented, nonempty cart needs a phone number, a valid destination, an approved template and an enabled connection. Recovery is off by default.
- One reminder per cart, at most one attempt per phone per 24 hours, within configured local sending hours. No reminders after seven days. A stopped/opted-out contact is suppressed across sources.
- Duplicate jobs do not send duplicate reminders. Provider timeouts are marked **unknown** and are not automatically retried; inspect the inbox before acting. If a worker dies during a request, a **sending** attempt is also ambiguous and must not be retried blindly.
- Checkout counts are observed outcomes, **not** attributed recovered revenue. Payment status belongs in Commerce payments. This release does not generate discounts, email/SMS recovery sequences, refunds, shipping labels or ERP/accounting integrations.
- Store events synchronize recovery state only; they do not import Shopify/WooCommerce products into Meta catalog or mirror full external orders into the native order manager. Meta's existing catalog sync remains separate.

## Other application integrations

WhatsApp messaging/templates/Flows/calling, Instagram messaging, web chat, Meta catalog sync, Razorpay/WhatsApp payments, Meta Ads and configured voice/AI services have their own setup surfaces. Their presence does not mean credentials or provider eligibility have been verified for your workspace.

## Provider references

- [Shopify webhook reference](https://shopify.dev/docs/api/webhooks/latest)
- [Shopify supported admin webhook events](https://help.shopify.com/en/manual/fulfillment/setup/notifications/webhooks)
- [WooCommerce webhooks](https://woocommerce.com/document/webhooks/)
- [WhatsApp Business Messaging Policy](https://business.whatsapp.com/policy)
