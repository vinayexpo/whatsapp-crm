/* Add to the store theme, after consent where your storefront requires it.
 * No credentials. Persists only an opaque click ID for up to 30 days.
 * Shopify: also writes a cart attribute, so native order webhooks retain attribution.
 * Custom checkout: copy CreativeConnectsAttribution.clickId() into your signed order.paid event.
 */
(function () {
  "use strict";
  const key = "creativeconnects_click";
  const valid = value => /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(value || "");
  let current = null;
  try {
    const incoming = new URL(location.href).searchParams.get("cc_click");
    const previous = JSON.parse(localStorage.getItem(key) || "null");
    current = valid(incoming) ? { id: incoming, until: Date.now() + 30 * 86400000 } : previous;
    if (!current || !valid(current.id) || current.until <= Date.now()) { localStorage.removeItem(key); current = null; }
    else localStorage.setItem(key, JSON.stringify(current));
  } catch { /* Attribution must never prevent checkout. */ }
  window.CreativeConnectsAttribution = { clickId: () => current?.until > Date.now() ? current.id : null };
  if (current && window.Shopify) {
    fetch((window.Shopify.routes?.root || "/") + "cart/update.js", {
      method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ attributes: { cc_click: current.id } }),
    }).catch(() => {});
  }
})();
