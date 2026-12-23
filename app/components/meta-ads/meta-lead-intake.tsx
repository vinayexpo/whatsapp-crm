import { useEffect, useState } from "react";
import { Alert, Button, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, MenuItem, Stack, Switch, TextField, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";

type Intake = {
  enabled: boolean;
  configured: boolean;
  owner: string | null;
  owners: { id: string; name: string }[];
  webhookPath: string;
  receipts: { id: number; form: string; ad?: string; campaign?: string; status: string; time: string; name: string | null }[];
  attribution?: { form: string; ad?: string; campaign?: string; received: number; assigned: number; qualified: number; booked: number; converted: number }[];
};

export function MetaLeadIntake({ accountId, name, onClose }: { accountId: string; name: string; onClose: () => void }) {
  const [data, setData] = useState<Intake>();
  const [enabled, setEnabled] = useState(false);
  const [owner, setOwner] = useState("");
  const [credentials, setCredentials] = useState({ pageToken: "", appSecret: "", verifyToken: "" });
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");
  const path = "/api/v1/ads/accounts/" + accountId + "/lead-intake";

  function fill(result: Intake) {
    setData(result);
    setEnabled(result.enabled);
    setOwner(result.owner ?? "");
  }

  async function action(run: () => Promise<void>) {
    setBusy(true);
    setNotice("");
    setError("");
    try { await run(); }
    catch (failure) { setError(failure instanceof Error ? failure.message : "Could not complete the lead intake request."); }
    finally { setBusy(false); }
  }

  async function read() {
    const response = await apiRequest<{ data: Intake }>(path);
    fill(response.data);
  }

  useEffect(() => { void action(read); }, [accountId]);

  async function save() {
    const result = await apiRequest<{ data: Intake }>(path, {
      method: "PATCH",
      body: JSON.stringify({ enabled, owner: owner || null, ...credentials }),
    });
    fill(result.data);
    setCredentials({ pageToken: "", appSecret: "", verifyToken: "" });
    setNotice("Lead intake settings saved.");
  }

  const callbackUrl = data ? window.location.origin + data.webhookPath : "";

  return (
    <Dialog open onClose={busy ? undefined : onClose} fullWidth maxWidth="sm">
      <DialogTitle>Meta lead intake ? {name}</DialogTitle>
      <DialogContent>
        <Stack spacing={2} sx={{ pt: 1 }}>
          <Typography variant="body2" color="text.secondary">
            Send submissions from this Facebook Page to your CRM and assign a follow-up. Connect the Page?s Lead Ads webhook in Meta after saving.
          </Typography>
          {error && <Alert severity="error">{error}</Alert>}
          {notice && <Alert severity="success">{notice}</Alert>}
          {data && <>
            <TextField label="Callback URL" value={callbackUrl} slotProps={{ input: { readOnly: true } }} fullWidth />
            <Typography variant="body2">
              In Meta Developers, select the Page object, use this callback URL and the same verify token, then subscribe the Page to leadgen.
            </Typography>
            <FormControlLabel control={<Switch checked={enabled} onChange={event => setEnabled(event.target.checked)} />} label="Enable lead intake" />
            <TextField select label="Follow-up owner" value={owner} onChange={event => setOwner(event.target.value)}>
              <MenuItem value="">Choose a team member</MenuItem>
              {data.owners.map(member => <MenuItem key={member.id} value={member.id}>{member.name}</MenuItem>)}
            </TextField>
            <TextField label="Page access token" type="password" autoComplete="new-password" value={credentials.pageToken}
              onChange={event => setCredentials(previous => ({ ...previous, pageToken: event.target.value }))} />
            <TextField label="Meta app secret" type="password" autoComplete="new-password" value={credentials.appSecret}
              onChange={event => setCredentials(previous => ({ ...previous, appSecret: event.target.value }))} />
            <TextField label="Webhook verify token" type="password" autoComplete="new-password" value={credentials.verifyToken}
              onChange={event => setCredentials(previous => ({ ...previous, verifyToken: event.target.value }))}
              helperText={data.configured ? "Leave credential fields blank to keep the saved values." : "Choose at least 16 characters and enter the same token in Meta."} />
            <Stack direction="row" sx={{ gap: 1, flexWrap: "wrap" }}>
              <Button disabled={busy || !data.configured} onClick={() => void action(async () => {
                const result = await apiRequest<{ data: { page: string } }>(path + "/check", { method: "POST" });
                setNotice("Page token verified for " + result.data.page + ".");
              })}>Verify Page token</Button>
              <Button disabled={busy} onClick={() => void action(read)}>Refresh submissions</Button>
            </Stack>
            {!!data.attribution?.length && <Stack spacing={1}>
              <Typography variant="subtitle2">Lead outcomes by source (last 90 days)</Typography>
              {data.attribution.map(row => <Stack key={[row.form, row.ad, row.campaign].join(":")} spacing={0.25}>
                <Typography variant="body2">{[row.campaign && "Campaign " + row.campaign, row.ad && "Ad " + row.ad, "Form " + row.form].filter(Boolean).join(" / ")}</Typography>
                <Typography variant="caption" color="text.secondary">{row.received} received, {row.assigned} assigned, {row.qualified} at qualified stage, {row.booked} booked, {row.converted} paid</Typography>
              </Stack>)}
            </Stack>}
            <Typography variant="subtitle2">Recent submissions</Typography>
            {!data.receipts.length && <Typography variant="body2" color="text.secondary">No submissions received yet.</Typography>}
            {data.receipts.map(receipt => <Stack key={receipt.id} direction="row" sx={{ alignItems: "center", justifyContent: "space-between", gap: 1 }}>
              <Typography variant="body2">{receipt.name || "Meta lead"} ? Form {receipt.form} ? {receipt.status}
                {receipt.time && " ? " + new Date(receipt.time).toLocaleString()}</Typography>
              {data.enabled && ["failed", "disabled"].includes(receipt.status) && (
                <Button size="small" disabled={busy} onClick={() => void action(async () => {
                  await apiRequest(path + "/receipts/" + receipt.id + "/retry", { method: "POST" });
                  await read();
                })}>Retry</Button>
              )}
            </Stack>)}
          </>}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button disabled={busy} onClick={onClose}>Close</Button>
        <Button variant="contained" disabled={busy || !data || (enabled && !owner)} onClick={() => void action(save)}>Save</Button>
      </DialogActions>
    </Dialog>
  );
}
