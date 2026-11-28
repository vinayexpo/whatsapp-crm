import { useEffect, useState } from "react";
import {
  Alert,
  Box,
  Button,
  Checkbox,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  FormControlLabel,
  MenuItem,
  Paper,
  Stack,
  TextField,
  Typography,
} from "@mui/material";
import { metaAdsApi, type AdCampaign } from "~/utils/meta-ads-api";
import { adsError } from "./ads-advanced-fields";

export function AdsDeliveryTools({
  campaign,
  currency,
  onUpdate,
}: {
  campaign: AdCampaign;
  currency: string;
  onUpdate: (c: AdCampaign) => void;
}) {
  const [period, setPeriod] = useState("last_7d"),
    [report, setReport] = useState<Awaited<ReturnType<typeof metaAdsApi.deliveryReport>> | null>(null),
    [busy, setBusy] = useState(false),
    [error, setError] = useState(""),
    [review, setReview] = useState(false);
  const [enabled, setEnabled] = useState(campaign.automation?.enabled ?? false),
    [limit, setLimit] = useState(String((campaign.automation?.limitMinor ?? 100000) / 100));
  const money = (n: number) => new Intl.NumberFormat("en-IN", { style: "currency", currency }).format(n);
  useEffect(() => {
    setEnabled(campaign.automation?.enabled ?? false);
    setLimit(String((campaign.automation?.limitMinor ?? 100000) / 100));
  }, [campaign.id, campaign.automation?.enabled, campaign.automation?.limitMinor]);
  return (
    <Stack spacing={2}>
      <Typography component="h2" variant="h6">
        Placement delivery and results
      </Typography>
      <Stack direction={{ xs: "column", sm: "row" }} spacing={1}>
        <TextField
          select
          label="Report period"
          value={period}
          onChange={(e) => {
            setPeriod(e.target.value);
            setReport(null);
          }}
          fullWidth
        >
          <MenuItem value="last_7d">Last 7 days</MenuItem>
          <MenuItem value="last_30d">Last 30 days</MenuItem>
          <MenuItem value="maximum">Maximum available history</MenuItem>
        </TextField>
        <Button
          disabled={busy}
          onClick={async () => {
            setBusy(true);
            setError("");
            try {
              setReport(await metaAdsApi.deliveryReport(campaign.id, period));
            } catch (e) {
              setError(adsError(e));
            } finally {
              setBusy(false);
            }
          }}
        >
          Load placement report
        </Button>
      </Stack>
      {error && <Alert severity="error">{error}</Alert>}
      {report && (
        <>
          <Typography variant="caption">
            Fetched {new Date(report.fetchedAt).toLocaleString()}. Meta reporting can be delayed. Placement eligibility
            and actual impressions are different.
          </Typography>
          {report.adsets.map((row) => {
            const t = row.targeting ?? {};
            const requested = (t.whatsapp_positions as string[] | undefined)?.includes("status"),
              effective = (t.effective_whatsapp_positions as string[] | undefined)?.includes("status");
            return (
              <Alert key={row.id} severity={requested && !effective ? "warning" : "info"}>
                {row.name}: {requested ? "WhatsApp Status requested. " : ""}
                {effective
                  ? "Meta reports Status in effective placements."
                  : requested
                    ? "Status is not confirmed in the returned effective placements. Review eligibility and delivery in Ads Manager."
                    : "No WhatsApp Status placement was returned."}
              </Alert>
            );
          })}
          {!report.rows.length && (
            <Typography color="text.secondary">Meta returned no placement results for this period.</Typography>
          )}
          {report.rows.map((row, index) => (
            <Paper key={index} variant="outlined" sx={{ p: 2 }}>
              <Typography sx={{ fontWeight: 700 }}>
                {row.publisher_platform} · {row.platform_position}
              </Typography>
              <Typography variant="body2">
                Spend {money(Number(row.spend ?? 0))} · {row.impressions ?? 0} impressions · {row.clicks ?? 0} clicks
              </Typography>
              <Typography variant="caption">
                {row.date_start} to {row.date_stop}
              </Typography>
              {!!row.actions?.length && (
                <Typography variant="body2" sx={{ overflowWrap: "anywhere" }}>
                  {row.actions.map((a) => `${a.action_type}: ${a.value}`).join(" · ")}
                </Typography>
              )}
            </Paper>
          ))}
        </>
      )}
      <Paper variant="outlined" sx={{ p: 2 }}>
        <Stack spacing={2}>
          <Typography component="h2" variant="h6">
            Automatic spend pause
          </Typography>
          <Typography variant="body2" color="text.secondary">
            Every five minutes, compare this campaign’s spend over Meta’s maximum available history with your threshold.
            Pause once when it is reached. This rule never resumes delivery or raises budgets.
          </Typography>
          {campaign.automation?.triggeredAt && (
            <Alert severity="success">
              Spend rule triggered {new Date(campaign.automation.triggeredAt).toLocaleString()}. It is now disabled.
            </Alert>
          )}
          {campaign.automation?.error && <Alert severity="error">{campaign.automation.error}</Alert>}
          <FormControlLabel
            label="Enable automatic campaign pause"
            control={<Checkbox checked={enabled} onChange={(_, on) => setEnabled(on)} />}
          />
          <TextField
            label={`Campaign spend threshold (${currency})`}
            type="number"
            value={limit}
            onChange={(e) => setLimit(e.target.value)}
            slotProps={{ htmlInput: { min: 1, step: 0.01 } }}
          />
          <Alert severity="info">
            This is not a hard spending cap: reporting delays and the check interval can allow additional spend. Meta’s
            billing and budget controls still apply.
          </Alert>
          <Button
            variant="outlined"
            disabled={busy || !Number.isFinite(Number(limit)) || Number(limit) < 1}
            onClick={() => setReview(true)}
          >
            Review automation
          </Button>
        </Stack>
      </Paper>
      <Dialog open={review} onClose={() => !busy && setReview(false)} fullWidth maxWidth="sm">
        <DialogTitle>{enabled ? "Enable automatic spend pause?" : "Disable automatic spend pause?"}</DialogTitle>
        <DialogContent>
          <Stack spacing={2}>
            {error && <Alert severity="error">{error}</Alert>}
            <Typography>
              {campaign.name}:{" "}
              {enabled
                ? `pause when Meta-reported campaign spend reaches ${money(Number(limit))}. Existing spend counts toward this threshold.`
                : "stop checking the saved spend threshold."}
            </Typography>
            <Typography variant="body2">
              Delivery will not be activated. Saving this rule authorizes its future pause action; reporting delays may
              allow spend above the threshold.
            </Typography>
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button disabled={busy} onClick={() => setReview(false)}>
            Cancel
          </Button>
          <Button
            variant="contained"
            disabled={busy}
            onClick={async () => {
              setBusy(true);
              setError("");
              try {
                onUpdate(await metaAdsApi.automation(campaign.id, enabled, Math.round(Number(limit) * 100)));
                setReview(false);
              } catch (e) {
                setError(adsError(e));
              } finally {
                setBusy(false);
              }
            }}
          >
            Confirm automation
          </Button>
        </DialogActions>
      </Dialog>
    </Stack>
  );
}
