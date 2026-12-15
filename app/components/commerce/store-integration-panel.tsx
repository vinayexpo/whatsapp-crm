import { useState } from "react";
import { Alert, Box, Button, FormControlLabel, Stack, Switch, TextField, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";

export type IntegratedStore = {
  uuid: string; provider: string; domain: string; enabled: boolean;
  catalog_sync_enabled?: boolean; catalog_synced_at?: string | null;
  catalog_error?: string | null; credentials_configured?: boolean;
  shop_domain?: string | null; api_currency?: string | null; webhooks_installed_at?: string | null; webhook_error?: string | null;
};

export function StoreIntegrationPanel({ store, onChange }: { store: IntegratedStore; onChange: () => Promise<void> }) {
  const [form, setForm] = useState({ shop_domain: store.shop_domain ?? "", access_token: "", shopify_secret: "", consumer_key: "", consumer_secret: "", currency: store.api_currency ?? "INR", catalog_sync_enabled: store.catalog_sync_enabled ?? false });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  if (store.provider === "custom") return null;
  const field = (key: "shop_domain" | "access_token" | "shopify_secret" | "consumer_key" | "consumer_secret", label: string, password = false) => (
    <TextField fullWidth label={label} type={password ? "password" : "text"} autoComplete={password ? "new-password" : "off"}
      value={form[key]} onChange={e => setForm({ ...form, [key]: e.target.value })}
      helperText={password && store.credentials_configured ? "Leave blank to keep the saved value." : undefined} />
  );
  const run = async (path: string, method: string, body?: object) => {
    setBusy(true); setError(""); setNotice("");
    try {
      await apiRequest(`/api/v1/commerce/stores/${store.uuid}/${path}`, { method, ...(body ? { body: JSON.stringify(body) } : {}) });
      setNotice(path === "credentials" ? "Credentials saved securely. You can now install webhooks and sync products." : "Job queued. Refresh this page to check its result.");
      if (path === "credentials") setForm(f => ({ ...f, access_token: "", shopify_secret: "", consumer_key: "", consumer_secret: "" }));
      await onChange();
    } catch (e) { setError(e instanceof Error ? e.message : "Connection failed. Check the values and retry."); }
    finally { setBusy(false); }
  };
  return <Box component="details" sx={{ mt: 2, "& > summary": { cursor: "pointer", color: "primary.dark", fontWeight: 600, py: 1 } }}>
    <summary>Catalog import &amp; native webhooks</summary>
    <Stack spacing={2} sx={{ mt: 2, maxWidth: 760 }}>
      <Typography variant="body2" color="text.secondary">Your store controls imported products and variants. Product events trigger imports; reconciliation runs every 15 minutes. Enable automatic Meta sync in Commerce setup to publish imported changes.</Typography>
      <Typography variant="body2" sx={{ overflowWrap: "anywhere" }}>Native webhook: /api/webhooks/commerce/{store.uuid}/{store.provider}</Typography>
      {store.catalog_synced_at && <Typography variant="body2">Last complete import: {new Date(store.catalog_synced_at).toLocaleString()}</Typography>}
      {store.catalog_error && <Alert severity="error">{store.catalog_error}</Alert>}
      {store.webhook_error && <Alert severity="error">{store.webhook_error}</Alert>}
      {store.webhooks_installed_at && <Typography variant="body2">Webhooks installed: {new Date(store.webhooks_installed_at).toLocaleString()}</Typography>}
      {error && <Alert severity="error" role="alert">{error}</Alert>}
      {notice && <Alert severity="success" role="status">{notice}</Alert>}
      <Box component="form" onSubmit={e => { e.preventDefault(); void run("credentials", "PUT", form); }}>
        <Stack spacing={2}>
          {store.provider === "shopify" ? <>
            {field("shop_domain", "Permanent Shopify domain (shop.myshopify.com)")}
            {field("access_token", "Shopify Admin API access token", true)}
            {field("shopify_secret", "Shopify app client secret", true)}
            <Typography variant="body2" color="text.secondary">Use a merchant-installed app with product, inventory, order and checkout access. Shopify approval and protected customer-data access may be required. Install the attribution snippet in your theme to retain click IDs.</Typography>
          </> : <>
            {field("consumer_key", "WooCommerce consumer key", true)}
            {field("consumer_secret", "WooCommerce consumer secret", true)}
            <Typography variant="body2" color="text.secondary">Use a read/write REST API key to install webhooks. Install the WooCommerce connector for checkout consent, cart recovery and click capture.</Typography>
          </>}
          <TextField label="Store currency" value={form.currency} onChange={e => setForm({ ...form, currency: e.target.value.toUpperCase() })} slotProps={{ htmlInput: { maxLength: 3 } }} helperText="Must match Commerce setup. For Shopify, the API's currency is authoritative." required />
          <FormControlLabel control={<Switch checked={form.catalog_sync_enabled} onChange={(_, checked) => setForm({ ...form, catalog_sync_enabled: checked })} />} label="Automatically import store products" />
          <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1 }}>
            <Button type="submit" variant="outlined" disabled={busy}>Save API credentials</Button>
            <Button disabled={busy || !store.enabled || !store.credentials_configured} onClick={() => void run("install-webhooks", "POST")}>Install / repair webhooks</Button>
            <Button disabled={busy || !store.enabled || !store.catalog_sync_enabled} onClick={() => void run("sync", "POST")}>Sync store products</Button>
          </Stack>
        </Stack>
      </Box>
      <Button component="a" href="/integrations/commerce-attribution.js" download sx={{ alignSelf: "start" }}>Download attribution snippet</Button>
    </Stack>
  </Box>;
}
