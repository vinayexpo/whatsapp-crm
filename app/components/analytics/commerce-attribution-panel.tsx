import { useCallback, useEffect, useState } from "react";
import { Alert, Box, Button, CircularProgress, Divider, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";

type Revenue = { currency: string; orders: number; revenue: number; cost?: number | null; roi?: number | null };
type Data = { campaigns: { uuid: string; name: string; clicks: number; currencies: Revenue[] }[]; recovery: Revenue[] };
const today = () => new Date().toISOString().slice(0, 10);
const money = (minor: number, currency: string) => {
  try { const f = new Intl.NumberFormat(undefined, { style: "currency", currency }); return f.format(minor / 10 ** (f.resolvedOptions().maximumFractionDigits ?? 2)); }
  catch { return `${currency} ${minor} minor units`; }
};

export function CommerceAttributionPanel() {
  const [data, setData] = useState<Data>();
  const [from, setFrom] = useState(() => new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
  const [to, setTo] = useState(today);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(false);
  const [campaign, setCampaign] = useState("");
  const [destination, setDestination] = useState("");
  const [link, setLink] = useState<{ url: string; button_suffix: string }>();
  const [cost, setCost] = useState({ amount: "", currency: "INR", spent_on: today() });
  const load = useCallback(async () => {
    setLoading(true); setError("");
    try { const r = await apiRequest<{ data: Data }>(`/api/v1/commerce/attribution?from=${from}&to=${to}`); setData(r.data); }
    catch (e) { setError(e instanceof Error ? e.message : "Could not load revenue. Retry."); }
    finally { setLoading(false); }
  }, [from, to]);
  useEffect(() => { if (from && to && from <= to) void load(); }, [load, from, to]);
  const action = async (fn: () => Promise<void>) => {
    setBusy(true); setError(""); setNotice("");
    try { await fn(); } catch (e) { setError(e instanceof Error ? e.message : "Could not save. Retry."); } finally { setBusy(false); }
  };
  return <Paper component="section" variant="outlined" sx={{ p: { xs: 2, md: 3 }, mb: 3 }} aria-labelledby="commerce-attribution-title">
    <Stack spacing={2.5}>
      <Box>
        <Typography id="commerce-attribution-title" variant="h6" component="h2">WhatsApp commerce attribution</Typography>
        <Typography variant="body2" color="text.secondary" sx={{ mt: 1, maxWidth: "75ch" }}>Paid orders linked to a tracked click within 30 days. Revenue is net of reported refunds, separated by currency. Clicks exclude recognizable preview bots but are not unique people. Costs are entered manually; ROI requires a cost greater than zero.</Typography>
      </Box>
      <Stack direction={{ xs: "column", sm: "row" }} sx={{ gap: 2, alignItems: { sm: "center" } }}>
        <TextField label="Revenue from (UTC)" type="date" value={from} onChange={e => setFrom(e.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
        <TextField label="Revenue to (UTC)" type="date" value={to} onChange={e => setTo(e.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
        <Button disabled={loading || !from || !to || from > to} onClick={() => void load()}>Refresh revenue</Button>
      </Stack>
      {from > to && <Alert severity="error">Choose an end date on or after the start date.</Alert>}
      {error && <Alert severity="error" action={<Button onClick={() => void load()}>Retry</Button>}>{error}</Alert>}
      {notice && <Alert severity="success" role="status">{notice}</Alert>}
      {loading && <CircularProgress size={24} aria-label="Loading commerce attribution" />}
      {data && <>
        {!data.campaigns.length && <Typography color="text.secondary">Create a campaign to track its store visits and paid orders.</Typography>}
        <Stack divider={<Divider />} spacing={2}>
          {data.campaigns.map(c => <Box key={c.uuid}>
            <Stack direction={{ xs: "column", sm: "row" }} sx={{ gap: 1, justifyContent: "space-between" }}>
              <Typography sx={{ fontWeight: 600, overflowWrap: "anywhere" }}>{c.name}</Typography>
              <Typography variant="body2">{c.clicks.toLocaleString()} tracked clicks</Typography>
            </Stack>
            {!c.currencies.length && <Typography variant="body2" color="text.secondary" sx={{ mt: 1 }}>No attributed paid orders or costs in this period.</Typography>}
            {c.currencies.map(r => <Typography key={r.currency} variant="body2" sx={{ mt: 1, fontVariantNumeric: "tabular-nums" }}>
              {r.orders} paid orders · {money(r.revenue, r.currency)} net revenue · Cost: {r.cost == null ? "Not entered" : money(r.cost, r.currency)} · ROI: {r.roi == null ? "Not available" : `${r.roi}%`}
            </Typography>)}
          </Box>)}
        </Stack>
        <Box>
          <Typography sx={{ fontWeight: 600 }}>Cart reminder revenue</Typography>
          {data.recovery.length ? data.recovery.map(r => <Typography variant="body2" key={r.currency}>{r.orders} paid orders · {money(r.revenue, r.currency)} net revenue</Typography>) : <Typography variant="body2" color="text.secondary">No paid orders linked to reminder clicks in this period.</Typography>}
        </Box>
        <Box component="details" sx={{ "& > summary": { cursor: "pointer", color: "primary.dark", fontWeight: 600, py: 1 } }}>
        <summary>Tracked links &amp; campaign costs</summary>
        <Stack spacing={2.5} sx={{ mt: 2 }}>
        <TextField label="Campaign for link or cost" select value={campaign} onChange={e => { setCampaign(e.target.value); setLink(undefined); }} fullWidth>
          {data.campaigns.map(c => <MenuItem value={c.uuid} key={c.uuid}>{c.name}</MenuItem>)}
        </TextField>
        <Box component="form" onSubmit={e => { e.preventDefault(); void action(async () => {
          const r = await apiRequest<{ data: { url: string; button_suffix: string } }>("/api/v1/commerce/tracked-links", { method: "POST", body: JSON.stringify({ campaign_uuid: campaign, destination }) });
          setLink(r.data);
        }); }}>
          <Stack spacing={2}>
            <Typography component="h3" sx={{ fontWeight: 600 }}>Create a tracked campaign link</Typography>
            <TextField fullWidth label="Store destination URL" type="url" value={destination} onChange={e => setDestination(e.target.value)} required helperText="Use HTTPS on an enabled store domain. Links in body variables are also tracked automatically." />
            <Button type="submit" variant="outlined" sx={{ alignSelf: "start" }} disabled={busy || !campaign}>Create tracked link</Button>
            {link && <Alert severity="success">
              <Typography variant="body2" sx={{ overflowWrap: "anywhere", userSelect: "all" }}>{link.url}</Typography>
              <Typography variant="body2" sx={{ mt: 1, overflowWrap: "anywhere", userSelect: "all" }}>For a URL button using /api/r/&#123;&#123;1&#125;&#125;, enter this suffix: {link.button_suffix}</Typography>
              <Button onClick={() => void navigator.clipboard.writeText(link.url).then(() => setNotice("Tracked link copied.")).catch(() => setError("Select and copy the link; clipboard access is unavailable."))}>Copy link</Button>
            </Alert>}
          </Stack>
        </Box>
        <Divider />
        <Box component="form" onSubmit={e => { e.preventDefault(); void action(async () => {
          const digits = new Intl.NumberFormat("en", { style: "currency", currency: cost.currency }).resolvedOptions().maximumFractionDigits ?? 2;
          if (!new RegExp(`^\\d+(?:\\.\\d{1,${digits || 1}})?$`).test(cost.amount) || (!digits && cost.amount.includes("."))) throw new Error("Enter a valid cost for the selected currency.");
          const [whole, fraction = ""] = cost.amount.split(".");
          const amount = Number(whole) * 10 ** digits + Number(fraction.padEnd(digits, "0"));
          if (!Number.isSafeInteger(amount) || amount > 100000000000) throw new Error("Cost is too large.");
          await apiRequest(`/api/v1/commerce/campaigns/${campaign}/cost`, { method: "PUT", body: JSON.stringify({ ...cost, amount }) });
          setNotice("Daily cost saved. Saving again replaces that day's cost for this currency."); await load();
        }); }}>
          <Stack spacing={2}>
            <Typography component="h3" sx={{ fontWeight: 600 }}>Record campaign cost</Typography>
            <Typography variant="body2" color="text.secondary">Enter the total cost for this campaign, date and currency, including messaging charges and other costs you want reflected in ROI.</Typography>
            <Stack direction={{ xs: "column", md: "row" }} sx={{ gap: 2 }}>
              <TextField label="Cost date (UTC)" type="date" value={cost.spent_on} onChange={e => setCost({ ...cost, spent_on: e.target.value })} slotProps={{ inputLabel: { shrink: true } }} required fullWidth />
              <TextField label="Cost currency" select value={cost.currency} onChange={e => setCost({ ...cost, currency: e.target.value })} fullWidth>{["INR", "USD", "EUR", "GBP", "AUD", "CAD", "SGD", "AED", "SAR", "JPY", "KRW", "BHD", "KWD", "OMR", "JOD", "TND"].map(c => <MenuItem value={c} key={c}>{c}</MenuItem>)}</TextField>
              <TextField label={`Cost (${cost.currency})`} value={cost.amount} onChange={e => setCost({ ...cost, amount: e.target.value })} slotProps={{ htmlInput: { inputMode: "decimal" } }} required fullWidth />
            </Stack>
            <Button type="submit" variant="outlined" sx={{ alignSelf: "start" }} disabled={busy || !campaign}>Save daily cost</Button>
          </Stack>
        </Box>
        </Stack>
        </Box>
      </>}
    </Stack>
  </Paper>;
}
