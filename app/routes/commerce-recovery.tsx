import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router";
import {
  Alert,
  Box,
  Button,
  Chip,
  CircularProgress,
  Divider,
  FormControlLabel,
  MenuItem,
  Paper,
  Stack,
  Switch,
  TextField,
  Typography,
  Dialog,
  DialogTitle,
  DialogContent,
  DialogActions,
} from "@mui/material";
import RefreshRounded from "@mui/icons-material/RefreshRounded";
import { AppLayout } from "~/components/app-layout/app-layout";
import { RoleGuard } from "~/components/role-guard/role-guard";
import { apiRequest } from "~/utils/api-client";
import { StoreIntegrationPanel, type IntegratedStore } from "~/components/commerce/store-integration-panel";
type Store = IntegratedStore & {
  uuid: string;
  name: string;
  provider: string;
  domain: string;
  enabled: boolean;
  last_event_at: string | null;
};
type Rules = {
  enabled: boolean;
  delay_minutes: number;
  timezone: string;
  start_hour: number;
  end_hour: number;
  template_uuid?: string;
};
type Cart = {
  id: number;
  uuid: string;
  customer_name: string | null;
  phone: string | null;
  status: string;
  total: number;
  currency: string;
  consented_at: string | null;
  opted_out_at: string | null;
  activity_at: string;
  order_session_id: number | null;
};
type Data = {
  settings: Rules;
  stores: Store[];
  templates: {
    uuid: string;
    name: string;
    body: string;
  }[];
  carts: {
    data: Cart[];
    current_page: number;
    last_page: number;
  };
  attempts: {
    id: number;
    commerce_cart_id: number;
    status: string;
    reason: string | null;
  }[];
  summary: Record<string, number>;
};
const base = "/api/v1/commerce";
const fail = (e: unknown) => (e instanceof Error ? e.message : "Could not complete the action. Try again.");
export function meta() {
  return [{ title: "Cart recovery — Creative Connects" }];
}
export default function CommerceRecovery() {
  const [data, setData] = useState<Data>();
  const [rules, setRules] = useState<Rules>({
    enabled: false,
    delay_minutes: 60,
    timezone: "Asia/Kolkata",
    start_hour: 9,
    end_hour: 20,
  });
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [page, setPage] = useState(1);
  const [store, setStore] = useState({ name: "", provider: "custom", domain: "" });
  const [pending, setPending] = useState<{ store: Store; action: "rename" | "rotate" | "delete" }>();
  const [newName, setNewName] = useState("");
  const [credential, setCredential] = useState<{
    secret: string;
    endpoint: string;
  }>();
  useEffect(() => {
    const id = error ? "recovery-error" : credential ? "recovery-secret" : notice ? "recovery-notice" : null;
    if (id) document.getElementById(id)?.scrollIntoView({ block: "nearest" });
  }, [error, notice, credential]);
  const load = useCallback(async () => {
    try {
      const r = await apiRequest<{
        data: Data;
      }>(`${base}/recovery?page=${page}`);
      setData(r.data);
      setRules(r.data.settings);
      setError("");
    } catch (e) {
      setError(fail(e));
    }
  }, [page]);
  useEffect(() => {
    void load();
  }, [load]);
  async function run(action: () => Promise<void>, message: string) {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await action();
      await load();
      setNotice(message);
    } catch (e) {
      setError(fail(e));
    } finally {
      setBusy(false);
    }
  }
  async function changeStore(s: Store, body: object) {
    const r = await apiRequest<{
      data: {
        secret: string | null;
      };
    }>(`${base}/stores/${s.uuid}`, { method: "PATCH", body: JSON.stringify(body) });
    if (r.data.secret)
      setCredential({ secret: r.data.secret, endpoint: `${window.location.origin}/api/webhooks/commerce/${s.uuid}` });
  }
  return (
    <AppLayout>
      <RoleGuard allow={["admin", "manager"]}>
        <Box data-recovery-review sx={{ flex: 1, minWidth: 0, overflowY: "auto", p: { xs: 2, md: 4 } }}>
          <Stack spacing={4} sx={{ maxWidth: 1200, mx: "auto", pb: 5 }}>
            <Stack
              direction={{ xs: "column", sm: "row" }}
              spacing={2}
              sx={{ justifyContent: "space-between", alignItems: { sm: "center" } }}
            >
              <Box>
                <Typography variant="h4" component="h1" sx={{ fontWeight: 700 }}>
                  Cart recovery
                </Typography>
                <Typography color="text.secondary" sx={{ mt: 1, maxWidth: 680 }}>
                  Recover consented carts on WhatsApp and your website.
                </Typography>
              </Box>
              <Button startIcon={<RefreshRounded />} onClick={() => void load()} disabled={busy}>
                Refresh
              </Button>
            </Stack>
            <Stack direction="row" sx={{ gap: 1, flexWrap: "wrap" }}>
              <Button component={Link} to="/commerce">
                Commerce setup
              </Button>
              <Button component={Link} to="/commerce-orders">
                Orders
              </Button>
              <Button component="a" href="#store-connections">
                Store connections
              </Button>
              <Button component="a" href="#integration-guide">
                Integration guide
              </Button>
            </Stack>
            {error && (
              <Alert id="recovery-error" severity="error" action={<Button onClick={() => void load()}>Retry</Button>}>
                {error}
              </Alert>
            )}
            {notice && (
              <Alert id="recovery-notice" severity="success" onClose={() => setNotice("")}>
                {notice}
              </Alert>
            )}
            {!data && !error && <CircularProgress aria-label="Loading cart recovery" />}
            {data && (
              <>
                <Paper variant="outlined" sx={{ p: { xs: 2, md: 3 }, borderRadius: 2 }}>
                  <Stack
                    spacing={3}
                    component="form"
                    onSubmit={(e) => {
                      e.preventDefault();
                      void run(async () => {
                        await apiRequest(`${base}/recovery`, { method: "PATCH", body: JSON.stringify(rules) });
                      }, "Recovery settings saved.");
                    }}
                  >
                    <Box>
                      <Stack direction="row" sx={{ alignItems: "center", gap: 2, flexWrap: "wrap" }}>
                        <Typography variant="h6" component="h2">
                          Reminder settings
                        </Typography>
                        <Chip
                          size="small"
                          label={data.settings.enabled ? "Enabled" : "Off"}
                          color={data.settings.enabled ? "success" : "default"}
                        />
                      </Stack>
                      <Typography color="text.secondary" sx={{ mt: 1 }}>
                        One reminder per cart. Purchases, cancellations and opt-outs stop recovery. A daily customer cap
                        applies.
                      </Typography>
                    </Box>
                    <FormControlLabel
                      control={
                        <Switch
                          checked={rules.enabled}
                          onChange={(e) => setRules({ ...rules, enabled: e.target.checked })}
                        />
                      }
                      label="Enable automatic recovery"
                    />
                    <Stack direction={{ xs: "column", md: "row" }} sx={{ gap: 2 }}>
                      <TextField
                        label="Wait after last cart activity (minutes)"
                        type="number"
                        required
                        value={rules.delay_minutes}
                        onChange={(e) => setRules({ ...rules, delay_minutes: Number(e.target.value) })}
                        slotProps={{ htmlInput: { min: 30, max: 10080 } }}
                        fullWidth
                      />
                      <TextField
                        label="Approved marketing template"
                        select
                        value={rules.template_uuid ?? ""}
                        onChange={(e) => setRules({ ...rules, template_uuid: e.target.value })}
                        fullWidth
                        helperText="Body must contain one variable {{1}} for the checkout link or resume instruction."
                      >
                        <MenuItem value="">Select a template</MenuItem>
                        {data.templates.map((t) => (
                          <MenuItem key={t.uuid} value={t.uuid}>
                            {t.name}
                          </MenuItem>
                        ))}
                      </TextField>
                    </Stack>
                    <Stack direction={{ xs: "column", sm: "row" }} sx={{ gap: 2 }}>
                      <TextField
                        label="Time zone"
                        value={rules.timezone}
                        onChange={(e) => setRules({ ...rules, timezone: e.target.value })}
                        fullWidth
                        required
                      />
                      <TextField
                        label="Send from (hour, 0–22)"
                        type="number"
                        value={rules.start_hour}
                        onChange={(e) => setRules({ ...rules, start_hour: Number(e.target.value) })}
                        fullWidth
                        slotProps={{ htmlInput: { min: 0, max: 22 } }}
                      />
                      <TextField
                        label="Send until (hour, 1–23)"
                        type="number"
                        value={rules.end_hour}
                        onChange={(e) => setRules({ ...rules, end_hour: Number(e.target.value) })}
                        fullWidth
                        slotProps={{ htmlInput: { min: 1, max: 23 } }}
                      />
                    </Stack>
                    {!data.templates.length && (
                      <Alert severity="info">
                        Create a marketing template in Templates and wait for Meta approval. Recovery uses the WhatsApp
                        account selected in Commerce setup. Include “Reply STOP to opt out” in your template.
                      </Alert>
                    )}
                    <Box>
                      <Button type="submit" variant="contained" disabled={busy}>
                        Save recovery settings
                      </Button>
                    </Box>
                  </Stack>
                </Paper>
                <Box component="section">
                  <Typography variant="h6" component="h2">
                    Carts and outcomes
                  </Typography>
                  <Typography color="text.secondary" sx={{ mt: 1, mb: 2 }}>
                    {data.summary.active ?? 0} active · {data.summary.converted ?? 0} checked out ·{" "}
                    {data.summary.cancelled ?? 0} cancelled. Checkout totals are not attributed recovery revenue.
                  </Typography>
                  {!data.carts.data.length ? (
                    <Paper variant="outlined" sx={{ p: 3 }}>
                      <Typography>No carts yet</Typography>
                      <Typography color="text.secondary" sx={{ mt: 1 }}>
                        Native carts appear after a customer sends or edits their cart in WhatsApp. Website carts appear
                        after your store sends a signed event. Anonymous carts without a phone number and consent cannot
                        receive reminders.
                      </Typography>
                    </Paper>
                  ) : (
                    <Stack divider={<Divider />} component={Paper} variant="outlined">
                      {data.carts.data.map((c) => {
                        const a = data.attempts.find((a) => a.commerce_cart_id === c.id);
                        return (
                          <Stack
                            key={c.uuid}
                            direction={{ xs: "column", md: "row" }}
                            sx={{ p: 2, justifyContent: "space-between", gap: 2 }}
                          >
                            <Box>
                              <Typography sx={{ fontWeight: 600 }}>{c.customer_name || "Website customer"}</Typography>
                              <Typography variant="body2" color="text.secondary">
                                {c.phone || "No phone"} · {c.order_session_id ? "WhatsApp" : "Website"}
                              </Typography>
                              <Typography variant="body2" color="text.secondary">
                                {new Date(c.activity_at).toLocaleString()}
                              </Typography>
                            </Box>
                            <Box>
                              <Typography>
                                {new Intl.NumberFormat("en-IN", { style: "currency", currency: c.currency }).format(
                                  c.total / 100,
                                )}
                              </Typography>
                              <Stack direction="row" sx={{ mt: 1, gap: 1, flexWrap: "wrap" }}>
                                <Chip size="small" label={c.status} />
                                <Chip
                                  size="small"
                                  label={
                                    c.opted_out_at ? "Opted out" : c.consented_at ? "Consent recorded" : "No consent"
                                  }
                                />
                              </Stack>
                            </Box>
                            <Box sx={{ maxWidth: 300 }}>
                              <Typography variant="body2">
                                {a
                                  ? `Reminder: ${a.status}`
                                  : c.status !== "active"
                                    ? "Recovery stopped"
                                    : !c.consented_at || c.opted_out_at
                                      ? "Reminder blocked"
                                      : "Waiting for eligibility checks"}
                              </Typography>
                              {a?.reason && (
                                <Typography variant="body2" color="text.secondary">
                                  {a.reason}
                                </Typography>
                              )}
                            </Box>
                          </Stack>
                        );
                      })}
                    </Stack>
                  )}
                  {data.carts.last_page > 1 && (
                    <Stack direction="row" sx={{ mt: 2, gap: 2, alignItems: "center" }}>
                      <Button disabled={page === 1 || busy} onClick={() => setPage(page - 1)}>
                        Previous
                      </Button>
                      <Typography>
                        Page {data.carts.current_page} of {data.carts.last_page}
                      </Typography>
                      <Button disabled={page >= data.carts.last_page || busy} onClick={() => setPage(page + 1)}>
                        Next
                      </Button>
                    </Stack>
                  )}
                </Box>
                <Box id="store-connections" component="section" sx={{ scrollMarginTop: 24 }}>
                  <Typography variant="h6" component="h2">
                    Store connections
                  </Typography>
                  <Typography color="text.secondary" sx={{ mt: 1, mb: 3 }}>
                    Connect Shopify or WooCommerce APIs to import products and install native webhooks. Custom websites
                    use signed server events. Checkout consent and store credentials must be configured before enabling recovery.
                  </Typography>
                  <Stack spacing={2}>
                    {data.stores.map((s) => (
                      <Paper key={s.uuid} variant="outlined" sx={{ p: 2 }}>
                        <Stack direction={{ xs: "column", md: "row" }} sx={{ justifyContent: "space-between", gap: 2 }}>
                          <Box>
                            <Typography sx={{ fontWeight: 600 }}>{s.name}</Typography>
                            <Typography color="text.secondary" sx={{ overflowWrap: "anywhere" }}>
                              {s.provider} · {s.domain}
                            </Typography>
                            <Typography variant="body2">
                              {!s.enabled
                                ? "Disconnected"
                                : s.last_event_at
                                  ? `Last event: ${new Date(s.last_event_at).toLocaleString()}`
                                  : "Waiting for first signed event"}
                            </Typography>
                            <Typography variant="body2" sx={{ overflowWrap: "anywhere", mt: 1 }}>
                              Endpoint: /api/webhooks/commerce/{s.uuid}
                            </Typography>
                          </Box>
                          <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1, alignContent: "start" }}>
                            <Button
                              disabled={busy}
                              onClick={() => {
                                setNewName(s.name);
                                setPending({ store: s, action: "rename" });
                              }}
                            >
                              Rename
                            </Button>
                            <Button
                              disabled={busy}
                              onClick={() =>
                                void run(
                                  () => changeStore(s, { enabled: !s.enabled }),
                                  s.enabled
                                    ? "Store disconnected. Recovery paused for its carts."
                                    : "Store reconnected.",
                                )
                              }
                            >
                              {s.enabled ? "Disconnect" : "Reconnect"}
                            </Button>
                            <Button disabled={busy} onClick={() => setPending({ store: s, action: "rotate" })}>
                              Rotate secret
                            </Button>
                            <Button
                              color="error"
                              disabled={busy}
                              onClick={() => setPending({ store: s, action: "delete" })}
                            >
                              Delete
                            </Button>
                          </Stack>
                        </Stack>
                        <StoreIntegrationPanel store={s} onChange={load} />
                      </Paper>
                    ))}
                  </Stack>
                  <Stack
                    component="form"
                    spacing={2}
                    sx={{ mt: 3 }}
                    onSubmit={(e) => {
                      e.preventDefault();
                      void run(async () => {
                        const r = await apiRequest<{
                          data: {
                            secret: string;
                            endpoint: string;
                          };
                        }>(`${base}/stores`, { method: "POST", body: JSON.stringify(store) });
                        setCredential(r.data);
                        setStore({ name: "", provider: "custom", domain: "" });
                      }, "Store added. Save the secret and configure its server integration.");
                    }}
                  >
                    <Typography component="h3" sx={{ fontWeight: 600 }}>
                      Add a store
                    </Typography>
                    <Stack direction={{ xs: "column", md: "row" }} sx={{ gap: 2 }}>
                      <TextField
                        label="Store name"
                        required
                        value={store.name}
                        onChange={(e) => setStore({ ...store, name: e.target.value })}
                        fullWidth
                      />
                      <TextField
                        label="Platform"
                        select
                        value={store.provider}
                        onChange={(e) => setStore({ ...store, provider: e.target.value })}
                        fullWidth
                      >
                        {[
                          ["custom", "Custom website"],
                          ["shopify", "Shopify"],
                          ["woocommerce", "WooCommerce"],
                        ].map(([v, l]) => (
                          <MenuItem key={v} value={v}>
                            {l}
                          </MenuItem>
                        ))}
                      </TextField>
                      <TextField
                        label="Checkout domain"
                        required
                        placeholder="shop.example.com"
                        helperText="Domain only, without https:// or a path."
                        value={store.domain}
                        onChange={(e) => setStore({ ...store, domain: e.target.value })}
                        fullWidth
                      />
                    </Stack>
                    <Box>
                      <Button type="submit" variant="outlined" disabled={busy}>
                        Add store connection
                      </Button>
                    </Box>
                  </Stack>
                  {credential && (
                    <Alert
                      id="recovery-secret"
                      severity="warning"
                      sx={{ mt: 3 }}
                      onClose={() => setCredential(undefined)}
                    >
                      <Typography sx={{ fontWeight: 600 }}>Save this secret now. It is shown only once.</Typography>
                      <Typography sx={{ overflowWrap: "anywhere", my: 1, userSelect: "all" }}>
                        {credential.secret}
                      </Typography>
                      <Typography sx={{ overflowWrap: "anywhere" }}>{credential.endpoint}</Typography>
                      <Button
                        onClick={() =>
                          void navigator.clipboard
                            .writeText(credential.secret)
                            .then(() => setNotice("Secret copied."))
                            .catch(() => setError("Clipboard unavailable. Select and copy the secret."))
                        }
                      >
                        Copy secret
                      </Button>
                    </Alert>
                  )}
                </Box>
                <Box id="integration-guide" component="section" sx={{ scrollMarginTop: 24 }}>
                  <Typography variant="h6" component="h2">
                    Connect your store
                  </Typography>
                  <Stack spacing={2} sx={{ mt: 2, maxWidth: 850 }}>
                    <Typography>
                      Send cart updates, checkout completions, payments and consent withdrawals from your store’s
                      server. Keep the same cart ID from browsing through purchase. Amounts use minor units (₹100 =
                      10000). Never put the signing secret in browser code.
                    </Typography>
                    <Typography>
                      For native WhatsApp carts, customers choose “Enable reminders” in the cart summary and reply
                      “RESUME CART” to return. Unsent WhatsApp carts are not visible to this application.
                    </Typography>
                    <Typography>
                      Save API credentials above for native product and order sync. Shopify checkout events require
                      customer-data access and explicit reminder consent. Install the WooCommerce connector for anonymous
                      cart activity; standard order webhooks alone cannot capture it. Custom websites can use the signed API.
                    </Typography>
                    <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1 }}>
                      <Button component="a" href="/integrations/commerce-recovery.md" target="_blank" rel="noopener">
                        Read integration guide
                      </Button>
                      <Button component="a" href="/integrations/commerce-client.mjs" download>
                        Download Node.js client
                      </Button>
                      <Button component="a" href="/integrations/shopify-bridge.mjs" download>
                        Download Shopify bridge
                      </Button>
                      <Button component="a" href="/integrations/creative-connects-recovery.php" download>
                        Download WooCommerce connector
                      </Button>
                    </Stack>
                    <Alert severity="info">
                      Also available in Commerce: Meta catalog sync, WhatsApp product carts, order management and
                      Razorpay / WhatsApp payment setup. Meta Ads, Instagram messaging, web chat and voice connections
                      have their own setup screens. Provider credentials and eligibility must be configured separately.
                    </Alert>
                  </Stack>
                </Box>
              </>
            )}
          </Stack>
        </Box>
        <Dialog
          open={!!pending}
          onClose={() => !busy && setPending(undefined)}
          fullWidth
          maxWidth="sm"
          aria-labelledby="recovery-dialog-title"
        >
          <DialogTitle id="recovery-dialog-title">
            {pending?.action === "rename"
              ? "Rename store"
              : pending?.action === "rotate"
                ? "Rotate signing secret?"
                : "Delete store connection?"}
          </DialogTitle>
          <DialogContent>
            {pending?.action === "rename" ? (
              <TextField
                autoFocus
                label="Store name"
                fullWidth
                value={newName}
                onChange={(e) => setNewName(e.target.value)}
                sx={{ mt: 1 }}
                slotProps={{ htmlInput: { maxLength: 100 } }}
              />
            ) : (
              <Typography>
                {pending?.action === "rotate"
                  ? "Existing signed requests will stop working until you update your store with the new secret."
                  : `Permanently delete ${pending?.store.name} and its cart/event history? This cannot be undone.`}
              </Typography>
            )}
          </DialogContent>
          <DialogActions>
            <Button onClick={() => setPending(undefined)} disabled={busy}>
              Cancel
            </Button>
            <Button
              variant="contained"
              color={pending?.action === "delete" ? "error" : "primary"}
              disabled={busy || (pending?.action === "rename" && !newName.trim())}
              onClick={() => {
                if (!pending) return;
                const { store: s, action } = pending;
                setPending(undefined);
                void run(
                  async () => {
                    if (action === "delete") await apiRequest(`${base}/stores/${s.uuid}`, { method: "DELETE" });
                    else await changeStore(s, action === "rename" ? { name: newName.trim() } : { rotate_secret: true });
                  },
                  action === "delete" ? "Store deleted." : action === "rename" ? "Store renamed." : "Secret rotated.",
                );
              }}
            >
              {pending?.action === "rename"
                ? "Save name"
                : pending?.action === "rotate"
                  ? "Rotate secret"
                  : "Delete store"}
            </Button>
          </DialogActions>
        </Dialog>
      </RoleGuard>
    </AppLayout>
  );
}
