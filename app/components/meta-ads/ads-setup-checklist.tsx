import { Alert, Box, Button, Chip, Stack, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";
import type { AdAccount, AdsReadiness } from "~/utils/meta-ads-api";
import { useState } from "react";

const labels = { facebook: "Facebook", instagram: "Instagram", whatsapp: "WhatsApp" };

export function AdsSetupChecklist({ account, onEdit }: { account: AdAccount; onEdit: () => void }) {
  const [result, setResult] = useState<AdsReadiness | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const readiness = result ?? account.readiness;

  async function check() {
    setBusy(true);
    setError("");
    try {
      const response = await apiRequest<{ data: AdsReadiness }>("/api/v1/ads/accounts/" + account.id + "/readiness", { method: "POST" });
      setResult(response.data);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Could not check this connection. Try again.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <Stack spacing={2} sx={{ mt: 2 }}>
      <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1 }}>
        <Button disabled={busy} variant="outlined" onClick={check}>{busy ? "Checking linked assets…" : "Check platform readiness"}</Button>
        <Button onClick={onEdit}>Fill connection details</Button>
      </Stack>
      {error && <Alert severity="error">{error}</Alert>}
      {readiness ? <>
        <Typography variant="caption" color="text.secondary">Checked {new Date(readiness.checkedAt).toLocaleString()}. Meta reviews and placement eligibility apply when publishing.</Typography>
        <Stack direction={{ xs: "column", md: "row" }} sx={{ gap: 3 }}>
          {(["facebook", "instagram", "whatsapp"] as const).map(platform => {
            const state = readiness.platforms[platform];
            return (
              <Box key={platform} sx={{ flex: 1, minWidth: 0 }}>
                <Stack direction="row" sx={{ alignItems: "center", flexWrap: "wrap", gap: 1, mb: 1 }}>
                  <Typography variant="subtitle2">{labels[platform]}</Typography>
                  <Chip size="small" color={state.ready ? "success" : "warning"} label={state.ready ? "Connection ready" : "Setup required"} />
                </Stack>
                <Box component="ul" sx={{ pl: 2.5, m: 0 }}>
                  {state.steps.map(step => <li key={step.label}><Typography variant="body2" sx={{ mb: 0.75 }}>{step.done ? "Complete" : "Required"} · {step.label}</Typography></li>)}
                </Box>
                {state.linkedId && <Typography variant="body2" sx={{ overflowWrap: "anywhere" }}>Linked Instagram ID: {state.linkedId}</Typography>}
                {state.linkedNumber && <Typography variant="body2">Linked WhatsApp: +{state.linkedNumber}</Typography>}
                {state.error && <Alert severity="error" sx={{ mt: 1, overflowWrap: "anywhere" }}>{state.error}</Alert>}
              </Box>
            );
          })}
        </Stack>
      </> : <Typography variant="body2" color="text.secondary">
        Check the ad account, Page and linked assets to see the setup steps for each platform.
        Save the Instagram account ID and Page-linked WhatsApp number using Fill connection details.
      </Typography>}
    </Stack>
  );
}
