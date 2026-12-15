# Store sync, cart recovery and campaign attribution

These modules are company-specific. Start at **Cart recovery ? Store connections**. Nothing imports or sends reminders until you configure and enable it. Provider fees, API access and Meta approval still apply.

## Shopify

1. Add a Shopify store using the exact public checkout domain, such as `shop.example.com`.
2. Expand **Catalog import & native webhooks**. Enter the permanent `shop.myshopify.com` domain, an installed app's Admin API access token, its client secret, and store currency. Secrets are encrypted and never returned. Blank secret fields keep existing values.
3. Grant product, inventory, order and checkout access as required by the features used. Protected customer-data approval and Shopify plan/API availability can limit phone numbers and checkout events. The module uses Admin GraphQL API version 2026-10.
4. Save credentials and enable imports. Choose **Install / repair webhooks**, refresh and verify the installation timestamp or error. Existing subscriptions at the same callback are reused.
5. Choose **Sync store products**. Imports are paginated through all variants. Product and inventory webhooks trigger fresh imports; reconciliation also runs every 15 minutes.
6. In Commerce setup, choose the matching currency, WhatsApp account and Meta catalog. Enable automatic Meta sync to publish imported changes. Meta submissions and conflicts remain visible in Products.
7. Install `commerce-attribution.js` in your storefront theme. It captures `cc_click` and stores it as a Shopify cart attribute. Collect explicit WhatsApp reminder consent as cart attribute `creativeconnects_whatsapp_consent=true`. A phone number or email marketing consent alone is insufficient.
8. Test checkout update, order creation, payment and refund events before enabling reminders. Use the native callback displayed on the connection; do not send the same topic through both the native callback and the optional bridge.

Installed topics: products/create, products/update, products/delete, inventory_levels/update, orders/create, orders/paid, orders/updated, orders/cancelled, checkouts/create and checkouts/update. Shopify validates permissions and available topics. Installation can partially succeed; repair retries missing subscriptions. Configure API access before relying on it. An optional `shopify-bridge.mjs` is supplied for merchants who prefer their own middleware.

## WooCommerce

1. Add the exact HTTPS store/checkout domain. Save its REST API consumer key and secret under the connection. Use a read/write key if installing webhooks; a read-only key can import products only.
2. Enable import and choose **Sync store products**. Variable products are expanded into their purchasable variations. Store currency must match Commerce setup.
3. Choose **Install / repair webhooks**. Product created/updated/deleted and order created/updated topics are installed with the store signing secret. After rotating this secret, repair the subscriptions so WooCommerce uses the new value.
4. Download `creative-connects-recovery.php`, install it as a plugin and activate it. Under **WooCommerce ? Creative Connects**, save the normalized endpoint and signing secret shown when adding the store. Use the endpoint without `/woocommerce` here.
5. The connector captures explicit consent and phone numbers in classic checkout, sends cart updates, stops recovery at order creation, and reports payments/refunds. Restore links expire after seven days and use current prices and stock. It also captures tracked click IDs and attaches them to orders.
6. Checkout Blocks/headless checkouts need their own consent/cart adapter using the contract below. The connector supports order click attribution for Blocks; it does not invent cart consent for that checkout.

Native webhooks and connector events are idempotent at order level: one paid order is counted once. Refund reports use cumulative amounts. Standard WooCommerce order webhooks alone do not capture abandoned carts.

## Custom stores: signed server contract

Use the generated `/api/webhooks/commerce/{store_uuid}` URL. Send the original JSON bytes with:

- `Content-Type: application/json`
- `X-Commerce-Timestamp`: Unix seconds within five minutes
- `X-Commerce-Signature`: lowercase hex HMAC-SHA256 of `timestamp + "." + rawBody`, using the store secret

Never put signing secrets or provider API tokens in browser JavaScript. The downloadable `commerce-client.mjs` creates and sends normalized events from your server. Persist events in a durable outbox and reuse the same event ID/body on retry, with a fresh signing timestamp.

```json
{
  "event_id": "unique-stable-event-id",
  "type": "cart.updated",
  "cart_id": "stable-cart-id",
  "occurred_at": "2026-12-15T10:00:00Z",
  "phone": "+919876543210",
  "customer_name": "Test customer",
  "items": [{"name": "Cotton shirt", "quantity": 1, "unit_price": 129900}],
  "total": 129900,
  "currency": "INR",
  "checkout_url": "https://shop.example.com/checkout?cart=private-restore-token",
  "whatsapp_consent": true
}
```

Amounts are integer minor units, not floating-point rupees. Phone numbers include `+` and country code. Checkout links use HTTPS on the exact registered domain, without credentials or a custom port. Keep private restore URLs out of logs. Maximum body: 128 KiB; maximum 100 cart lines.

Types: `cart.updated`, `checkout.completed`, `order.paid`, `cart.cancelled`, `consent.revoked`. Keep the **same cart ID** across cart, checkout and order events. Completion, cancellation and revocation require the event ID, type, cart ID and original occurrence timestamp. Send checkout completion immediately when an order is created, before waiting for payment. Completed carts cannot reopen; a new session needs a new cart ID. Older cart updates are ignored. Revocation suppresses future reminders; new cart events do not override an existing opt-out.

### Paid orders and refunds

Capture `cc_click` from the tracked destination URL using `commerce-attribution.js`, or your own first-party capture. Retain the most recent click for at most 30 days and save it with the checkout/order. The snippet exposes `window.CreativeConnectsAttribution.clickId()`. Only your trusted backend sends payment confirmation:

```json
{
  "event_id": "order-81-payment-v1",
  "type": "order.paid",
  "cart_id": "stable-cart-id",
  "order_id": "81",
  "occurred_at": "2026-12-15T10:30:00Z",
  "total": 129900,
  "currency": "INR",
  "click_id": "opaque-uuid-from-tracked-click",
  "refunded_total": 0
}
```

For refunds or reconciliation, resend the same order ID with a **new event ID and newer original timestamp**, original gross order total and cumulative refunded total. Do not send negative totals or refund deltas. Paid orders without a valid click are recorded for reconciliation but do not inflate attributed campaign revenue. Unpaid checkout completions never count as revenue.

### Custom product sync

Send a signed POST to `/api/webhooks/commerce/{store_uuid}/products`, using the same headers. Payload: `external_id`, `occurred_at`, `currency`, `name`, `description`, `base_price` (minor units), `images` (HTTPS URLs), `product_url` (registered HTTPS domain), `is_active`, `availability` (`in stock`, `out of stock`, `preorder`), and optional `brand`. Send one record per purchasable variant. To withdraw an item, update it with `is_active=false` and `availability="out of stock"`. Older source timestamps are ignored. Product IDs are namespaced per connection to avoid SKU collisions.

## Recovery settings and templates

1. Choose the WhatsApp account in Commerce setup.
2. Create an approved **marketing** template and include opt-out instructions such as “Reply STOP to opt out.”
3. For native WhatsApp carts, use a body template with exactly one positional variable `{{1}}` for the resume instruction. Native customers explicitly enable reminders and reply **RESUME CART** to review their cart.
4. For website carts, use that body template for a tracked checkout link, or one dynamic URL button with approved URL `https://creativeconnects.web.id/api/r/{{1}}`. Button templates may have no body variables or exactly `{{1}}`; optional footer, no media header or extra buttons. The generated opaque suffix opens the saved checkout URL.
5. Choose delay, timezone and sending hours, then enable recovery. Reminders are checked every five minutes, with a minimum 30-minute idle delay. One reminder per cart, at most one attempt per customer per 24 hours, and none after seven days.
6. Purchases, cancellations, disconnects and opt-outs suppress reminders. Provider timeouts are ambiguous and are not blindly retried. Inspect the inbox before manually acting on an unknown attempt.

If using native and website carts together, select the body template for both. A website URL-button template cannot resume a native WhatsApp session. Unsent device-local WhatsApp carts cannot be observed.

## Analytics and campaign links

At **Analytics ? WhatsApp commerce attribution**:

- Review tracked clicks and attributed paid orders in the selected UTC date range.
- Body variables that contain a complete HTTPS URL on an enabled store domain are automatically replaced with a tracked link during campaign sends. Static text inside an approved Meta template cannot be rewritten.
- Expand **Tracked links & campaign costs** to create a link manually. Paste it into a body variable. For a template with approved button URL `https://creativeconnects.web.id/api/r/{{1}}`, paste its generated button suffix into the campaign's URL-button suffix field.
- Redirects add WhatsApp UTM parameters and an opaque `cc_click`. No phone number or email appears in tracking URLs. Recognizable crawlers and HEAD requests are excluded; remaining click counts are not guaranteed unique humans.
- The store must carry the click ID into its signed paid-order event. Attribution requires the same company, the same destination store domain and a payment within 30 days of the click. Orders are deduplicated per store and external order ID.
- Net revenue subtracts reported cumulative refunds. Different currencies are never added together. Recovery-link revenue appears separately from campaigns. Attribution does not claim causal uplift or track customers across browsers.
- Enter each campaign's daily cost and currency. Saving again replaces that day's total. ROI is `(net attributed revenue - entered cost) / entered cost × 100`, shown only for positive costs in that date range. Costs are not automatically fetched from Meta billing.

## Verification and operations

Test a cart, consent withdrawal, duplicate webhook, completed checkout, paid order and refund using your own test customer before activation. Verify product/variant prices, images and availability, including a deleted/out-of-stock item. Imports treat your external store as the source of truth; review Meta conflicts in Products. Full external fulfillment/order editing remains in Shopify/WooCommerce.

Retry 429/5xx with bounded backoff. Inspect 401 (signature/time), 404 (disconnected store), 409 (event ID reused with another body), 413 (size), and 422 (validation) instead of retrying indefinitely. Monitor import/webhook errors and last-success timestamps in Store connections. External credentials and merchant approval cannot be validated without connecting the actual store.

Provider references: [Shopify webhooks](https://shopify.dev/docs/api/webhooks/latest), [Shopify product variants](https://shopify.dev/docs/api/admin-graphql/latest/queries/productVariants), [WooCommerce REST API](https://developer.woocommerce.com/docs/apis/rest-api/).
