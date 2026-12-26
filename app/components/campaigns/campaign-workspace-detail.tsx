import { useEffect, useState } from "react";
import { Alert, Button, Checkbox, Chip, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, LinearProgress, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import { Link } from "react-router";
import { apiRequest } from "~/utils/api-client";
import { PaginatedListFooter } from "~/components/common/paginated-list-footer";
import { campaignSenderLabel, type WorkspaceCampaign } from "./campaign-workspace-types";
import type { CampaignCheck } from "./campaign-preflight";

type Recovery = { label: string; hint: string; retryable: boolean; providerCode?: number | null; retryAvailableAt?: string | null };
type Recipient = { id: string; contactName: string | null; contactHandle: string | null; status: string; failureReason: string | null; recovery: Recovery | null };
type RecipientPage = {
  rows: Recipient[];
  test: { templateId: string; variables: Record<string, string>; media: string | null } | null;
  meta: { page: number; lastPage: number; total: number };
};

export function CampaignWorkspaceDetail({ campaign, initialStatus, canManage, canRecover, onClose }: {
  campaign: WorkspaceCampaign; initialStatus: string; canManage: boolean; canRecover: boolean; onClose: () => void;
}) {
  const [status, setStatus] = useState(initialStatus);
  const [page, setPage] = useState(1);
  const [list, setList] = useState<RecipientPage>();
  const [busy, setBusy] = useState(true);
  const [error, setError] = useState("");
  const [check, setCheck] = useState<CampaignCheck>();
  const [action, setAction] = useState<"check" | "test">();
  const [actionError, setActionError] = useState("");
  const [testOpen, setTestOpen] = useState(false);
  const [number, setNumber] = useState("");
  const [confirmed, setConfirmed] = useState(false);
  const [notice, setNotice] = useState("");
  const path = "/api/v1/campaigns/" + campaign.id;

  useEffect(() => {
    const controller = new AbortController();
    const query = new URLSearchParams({ page: String(page) });
    if (status) query.set("status", status);
    setBusy(true);
    setError("");
    apiRequest<{ data: RecipientPage }>(path + "/workspace-recipients?" + query, { signal: controller.signal })
      .then(({ data }) => { if (!controller.signal.aborted) setList(data); })
      .catch((failure: unknown) => { if (!controller.signal.aborted) setError(failure instanceof Error ? failure.message : "Could not load recipients."); })
      .finally(() => { if (!controller.signal.aborted) setBusy(false); });
    return () => controller.abort();
  }, [path, page, status]);

  async function runCheck(issuePage = 1) {
    setAction("check");
    setActionError("");
    setNotice("");
    try {
      const { data } = await apiRequest<{ data: CampaignCheck }>(path + "/saved-preflight?issuePage=" + issuePage);
      setCheck(data);
    } catch (failure) {
      setActionError(failure instanceof Error ? failure.message : "Could not check the saved audience.");
    } finally {
      setAction(undefined);
    }
  }

  const digits = number.trim().replace(/^\+/, "").replace(/[ ()-]/g, "");
  async function sendTest() {
    if (!list?.test || !confirmed || action || !/^[1-9]\d{7,14}$/.test(digits)) return;
    setAction("test");
    setActionError("");
    setNotice("");
    try {
      await apiRequest("/api/v1/campaigns/test-send", { method: "POST", body: JSON.stringify({ ...list.test, phone: digits, confirm: true }) });
      setNotice("Meta accepted the test for delivery. Check the message on the team device.");
      setConfirmed(false);
      setTestOpen(false);
    } catch (failure) {
      setActionError(failure instanceof Error ? failure.message : "Could not send the test.");
    } finally {
      setAction(undefined);
    }
  }

  return (
    <Dialog open onClose={action === "test" ? undefined : onClose} fullWidth maxWidth="md">
      <DialogTitle>{campaign.name}</DialogTitle>
      <DialogContent dividers>
        <Stack spacing={2}>
          <Stack direction={{ xs: "column", sm: "row" }} sx={{ gap: 1.5, flexWrap: "wrap" }}>
            <Info label="Audience" value={campaign.audienceName || "Audience unavailable"} />
            <Info label="Template" value={campaign.template || "Custom message"} />
            <Info label="Sending account" value={campaign.senders.map(campaignSenderLabel).join(", ") || (campaign.configuredSender
              ? campaignSenderLabel(campaign.configuredSender) + " (template)" : "No sender recorded")} />
          </Stack>
          <Stack direction="row" sx={{ gap: 1, flexWrap: "wrap" }}>
            {canManage && campaign.canPreflight && <Button variant="outlined" disabled={!!action} onClick={() => void runCheck()}>
              {action === "check" ? "Checking" : "Run preflight"}
            </Button>}
            {canManage && list?.test && <Button variant="outlined" disabled={!!action} onClick={() => { setTestOpen(!testOpen); setConfirmed(false); }}>
              {testOpen ? "Hide test send" : "Test send"}
            </Button>}
            {canRecover && campaign.counts.failed > 0 && <Button component={Link} to={"/operations?tab=recovery&campaign=" + campaign.id}>Open message recovery</Button>}
          </Stack>
          {actionError && <Alert severity="error">{actionError}</Alert>}
          {notice && <Alert severity="success">{notice}</Alert>}
          {testOpen && <Paper variant="outlined" sx={{ p: 2 }}>
            <Stack spacing={1}>
              <Typography variant="subtitle2">Send one test using the saved template</Typography>
              <TextField label="Team WhatsApp number with country code" size="small" type="tel" value={number}
                onChange={event => { setNumber(event.target.value); setConfirmed(false); }} />
              <FormControlLabel control={<Checkbox checked={confirmed} onChange={event => setConfirmed(event.target.checked)} />}
                label="This team member agreed to receive the test" />
              <Button variant="contained" sx={{ alignSelf: "flex-start" }} disabled={!!action || !confirmed || !/^[1-9]\d{7,14}$/.test(digits)}
                onClick={() => void sendTest()}>{action === "test" ? "Sending test" : "Send one test message"}</Button>
            </Stack>
          </Paper>}
          {check && <Paper variant="outlined" sx={{ p: 2 }}>
            <Stack spacing={1}>
              <Typography variant="subtitle2">Current eligibility of the saved audience</Typography>
              <Stack direction="row" sx={{ gap: 1, flexWrap: "wrap" }}>
                {Object.entries(check.counts).filter(([, value]) => value > 0).map(([key, value]) => (
                  <Chip key={key} size="small" label={key.replaceAll("_", " ") + " " + value} />
                ))}
              </Stack>
              {check.rows.map(row => <Typography variant="body2" key={row.id}>{row.name} / {row.reason.replaceAll("_", " ")}{row.template && " / " + row.template}</Typography>)}
              {(check.issuePages ?? 1) > 1 && <PaginatedListFooter page={check.issuePage ?? 1} lastPage={check.issuePages ?? 1}
                onPageChange={value => { if (!action) void runCheck(value); }} />}
            </Stack>
          </Paper>}
          <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "center", gap: 1, flexWrap: "wrap" }}>
            <Typography variant="h6">Recipients {list && !busy ? "(" + list.meta.total + ")" : ""}</Typography>
            <TextField select size="small" label="Recipient status" value={status} sx={{ minWidth: 150 }}
              onChange={event => { setStatus(event.target.value); setPage(1); setBusy(true); }}>
              <MenuItem value="">All statuses</MenuItem>
              {["pending", "sent", "delivered", "read", "replied", "failed"].map(item => <MenuItem key={item} value={item} sx={{ textTransform: "capitalize" }}>{item}</MenuItem>)}
            </TextField>
          </Stack>
          {busy && <LinearProgress aria-label="Loading recipients" />}
          {error && <Alert severity="error">{error}</Alert>}
          {!busy && !error && list && <>
            {!list.rows.length && <Typography color="text.secondary">No recipients match this status.</Typography>}
            {list.rows.map(row => <Paper key={row.id} variant="outlined" sx={{ p: 1.5 }}>
              <Stack direction="row" sx={{ justifyContent: "space-between", gap: 1, flexWrap: "wrap" }}>
                <Typography variant="subtitle2">{row.contactName || row.contactHandle || "Contact unavailable"}</Typography>
                <Chip size="small" label={row.status} color={row.status === "failed" ? "error" : "default"} />
              </Stack>
              {row.contactHandle && row.contactName && <Typography variant="caption" color="text.secondary">{row.contactHandle}</Typography>}
              {row.status === "failed" && <Stack spacing={0.5} sx={{ mt: 1 }}>
                <Typography variant="body2" sx={{ overflowWrap: "anywhere" }}>{row.failureReason || "No provider detail was recorded."}</Typography>
                {row.recovery && <Typography variant="caption" color="text.secondary">
                  {row.recovery.providerCode ? "Provider code " + row.recovery.providerCode + " / " : ""}
                  {row.recovery.retryable ? "Eligible for retry" : row.recovery.label}. {row.recovery.hint}
                  {row.recovery.retryAvailableAt && !row.recovery.retryable ? " Recheck after " + new Date(row.recovery.retryAvailableAt).toLocaleString() + "." : ""}
                </Typography>}
              </Stack>}
            </Paper>)}
            <PaginatedListFooter page={page} lastPage={list.meta.lastPage} onPageChange={setPage} />
          </>}
        </Stack>
      </DialogContent>
      <DialogActions><Button disabled={action === "test"} onClick={onClose}>Close</Button></DialogActions>
    </Dialog>
  );
}

function Info({ label, value }: { label: string; value: string }) {
  return <Stack sx={{ flex: "1 1 160px", minWidth: 0, overflowWrap: "anywhere" }}>
    <Typography variant="caption" color="text.secondary">{label}</Typography>
    <Typography variant="body2">{value}</Typography>
  </Stack>;
}
