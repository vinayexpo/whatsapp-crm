import { useEffect, useState } from "react";
import { Alert, Button, Dialog, DialogActions, DialogContent, DialogTitle, Paper, Stack, TextField, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";

type Quote = {uuid: string; title: string; terms: string; reference: string; status: string; total: number; requested_amount: number; expires_at: string; payment_sent_at: string | null};
type SalesData = { canRequestPayment: boolean; fields: { key: string; label: string }[]; requirements: Record<string, string>; quotes: Quote[]; reminders: { id: number; kind: string; status: string; due_at: string }[] };
const money = (minor: number) => new Intl.NumberFormat("en-IN", { style: "currency", currency: "INR" }).format(minor / 100);

export function SalesQuotes({ conversationId, channel }: { conversationId: string; channel: string }) {
  const [open, setOpen] = useState(false);
  const [draft, setDraft] = useState(false);
  const [data, setData] = useState<SalesData>();
  const [form, setForm] = useState({ title: "", terms: "", total: "", deposit: "", days: "7" });
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [confirmation, setConfirmation] = useState<{ quote: Quote; action: "send" | "payment" }>();
  const [recovery, setRecovery] = useState<Record<string, string>>({});
  const path = "/api/v1/conversations/" + conversationId + "/sales";
  async function call(url: string, body?: object) {
    setBusy(true);
    setError("");
    try {
      const result = await apiRequest<{ data: SalesData }>(url, body ? { method: "POST", body: JSON.stringify(body) } : undefined);
      setData(result.data);
      return true;
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Unable to update quotes.");
      return false;
    } finally {
      setBusy(false);
    }
  }
  useEffect(() => { if (open) void call(path); }, [open, path]);
  const minor = (value: string) => /^\d+(\.\d{1,2})?$/.test(value) ? Math.round(Number(value) * 100) : 0;
  const total = minor(form.total);
  const amount = form.deposit ? minor(form.deposit) : total;
  return <>
    <Button size="small" onClick={() => setOpen(true)}>{channel === "whatsapp" ? "Sales & quotes" : "Sales details"}</Button>
    <Dialog open={open} onClose={busy ? undefined : () => setOpen(false)} fullWidth maxWidth="sm">
      <DialogTitle>Sales & quotes</DialogTitle>
      <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        {error && <Alert severity="error">{error}</Alert>}
        {!!data?.fields.length && <Paper variant="outlined" sx={{ p: 1.5 }}>
          <Typography variant="subtitle2">Customer requirements</Typography>
          {data.fields.map(field => <Typography key={field.key} variant="body2" sx={{ overflowWrap: "anywhere" }}>
            <strong>{field.label}</strong> {data.requirements[field.key] || "Awaiting answer"}
          </Typography>)}
        </Paper>}
        {channel === "whatsapp" && data && <>
          <Stack direction="row" spacing={1}>
            <Button disabled={busy} variant="outlined" onClick={() => setDraft(!draft)}>{draft ? "Hide draft" : "New quote"}</Button>
            <Button disabled={busy} onClick={() => void call(path)}>Refresh</Button>
          </Stack>
          {draft && <Stack spacing={1}>
            <TextField label="Quote title" value={form.title} onChange={event => setForm({ ...form, title: event.target.value })} />
            <TextField label="Items and terms" multiline minRows={2} value={form.terms} onChange={event => setForm({ ...form, terms: event.target.value })} />
            <TextField label="Total in INR" value={form.total} onChange={event => setForm({ ...form, total: event.target.value })} />
            <TextField label="Deposit in INR (optional)" helperText="Leave blank to request the full amount." value={form.deposit} onChange={event => setForm({ ...form, deposit: event.target.value })} />
            <TextField label="Valid for days" type="number" value={form.days} onChange={event => setForm({ ...form, days: event.target.value })} />
            <Button variant="contained" disabled={busy || !form.title.trim() || !form.terms.trim() || amount < 100 || amount > total}
              onClick={() => void call(path, { title: form.title, terms: form.terms, total, requestedAmount: amount, validDays: Number(form.days) })
                .then(success => { if (success) { setDraft(false); setForm({ title: "", terms: "", total: "", deposit: "", days: "7" }); } })}>Save draft</Button>
          </Stack>}
          {!data.quotes.length && <Typography variant="body2" color="text.secondary">No quotes in this conversation yet.</Typography>}
          {data.quotes.map(quote => <Paper key={quote.uuid} variant="outlined" sx={{ p: 1.5 }}>
            <Typography variant="subtitle2">{quote.title} ? {quote.reference}</Typography>
            <Typography variant="body2" sx={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{quote.terms}</Typography>
            <Typography variant="body2">{money(quote.total)} total ? {money(quote.requested_amount)} requested ? {quote.status.replaceAll("_", " ")}</Typography>
            <Stack direction="row" sx={{ flexWrap: "wrap" }}>
              {quote.status === "draft" && <Button disabled={busy} onClick={() => setConfirmation({ quote, action: "send" })}>Send quote</Button>}
              {data.canRequestPayment && ["accepted", "payment_pending"].includes(quote.status) && !quote.payment_sent_at && <Button disabled={busy}
                onClick={() => setConfirmation({ quote, action: "payment" })}>Send payment request</Button>}
              {data.canRequestPayment && quote.status === "payment_pending" && <Button disabled={busy}
                onClick={() => void call(path + "/" + quote.uuid, { action: "refresh" })}>Verify payment</Button>}
            </Stack>
            {data.canRequestPayment && quote.status === "accepted" && <Stack direction="row" sx={{ mt: 1, gap: 1 }}>
              <TextField size="small" label="Existing Razorpay link ID" value={recovery[quote.uuid] ?? ""}
                onChange={event => setRecovery(previous => ({ ...previous, [quote.uuid]: event.target.value }))} />
              <Button disabled={busy || !recovery[quote.uuid]?.trim()}
                onClick={() => void call(path + "/" + quote.uuid, { action: "refresh", providerId: recovery[quote.uuid].trim() })}>Recover link</Button>
            </Stack>}
          </Paper>)}
          {confirmation && <Alert severity="warning">
            Send {confirmation.action === "send" ? "quote" : "payment request"} for {confirmation.quote.reference} to this WhatsApp conversation?
            <Stack direction="row">
              <Button disabled={busy} onClick={() => setConfirmation(undefined)}>Cancel</Button>
              <Button disabled={busy} onClick={() => void call(path + "/" + confirmation.quote.uuid, { action: confirmation.action })
                .then(success => { if (success) setConfirmation(undefined); })}>Confirm send</Button>
            </Stack>
          </Alert>}
          {!!data.reminders.length && <Typography variant="body2" color="text.secondary">
            Recent reminders: {data.reminders.map(row => row.kind + " (" + row.status.replaceAll("_", " ") + ")").join(", ")}
          </Typography>}
        </>}
      </Stack></DialogContent>
      <DialogActions><Button disabled={busy} onClick={() => setOpen(false)}>Close</Button></DialogActions>
    </Dialog>
  </>;
}
