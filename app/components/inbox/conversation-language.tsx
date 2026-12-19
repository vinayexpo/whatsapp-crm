import { useState } from "react";
import { Alert, Button, Dialog, DialogActions, DialogContent, DialogTitle, MenuItem, Stack, TextField, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";
import { useRemote, Loading } from "~/components/operations/shared";

type LanguageOptions = { languages: Record<string, string>; preferredLanguage: string | null };
type Translation = { data: { text: string } };

const settingsPath = "/api/v1/language/settings";

export function CompanyLanguageSettings() {
  const settings = useRemote<{ enabled: boolean }>(settingsPath);
  const [scenario, setScenario] = useState("telugu");
  const [quality, setQuality] = useState<{message: string; reply: string; checks: Record<string, boolean | null>} | null>(null);
  const [checking, setChecking] = useState(false);
  const [qualityError, setQualityError] = useState("");

  async function runQualityCheck() {
    setChecking(true);
    setQuality(null);
    setQualityError("");
    try {
      const response = await apiRequest<{data: NonNullable<typeof quality>}>("/api/v1/language/quality", {
        method: "POST", body: JSON.stringify({ scenario }),
      });
      setQuality(response.data);
    } catch (failure) {
      setQualityError(failure instanceof Error ? failure.message : "Could not run the language check.");
    } finally {
      setChecking(false);
    }
  }

  if (!settings.data) return <Loading error={settings.error} retry={settings.load} />;

  return (
    <Stack spacing={2} sx={{ alignItems: "flex-start" }}>
      <Typography variant="h6">Customer language</Typography>
      <Typography variant="body2">
        Match the customer's language and writing script in existing AI chatbot and automation replies.
        This setting applies to the company and uses its existing AI provider and usage limits.
      </Typography>
      {settings.error && <Alert severity="error">{settings.error}</Alert>}
      {settings.notice && <Alert severity="success">{settings.notice}</Alert>}
      <Button
        variant="outlined"
        disabled={settings.busy}
        onClick={() => settings.act(settingsPath, { enabled: !settings.data?.enabled }, "PUT", "Language setting saved.")}
      >
        {settings.data.enabled ? "Turn off language matching" : "Turn on language matching"}
      </Button>
      <Typography variant="h6">Test multilingual replies</Typography>
      <Typography variant="body2" color="text.secondary">
        Run a sample with your configured AI provider. The test checks the reply language, name, INR 3500 price,
        18 March 2027 date, and whether it correctly leaves the booking unconfirmed. Review the result before enabling language matching.
      </Typography>
      <TextField select label="Sample language" value={scenario} disabled={checking} onChange={event => { setScenario(event.target.value); setQuality(null); }}>
        <MenuItem value="telugu">Telugu</MenuItem>
        <MenuItem value="hindi">Hindi</MenuItem>
        <MenuItem value="mixed">Mixed Telugu and English</MenuItem>
      </TextField>
      <Button variant="outlined" disabled={checking} onClick={runQualityCheck}>{checking ? "Testing?" : "Run AI quality check"}</Button>
      {qualityError && <Alert severity="error">{qualityError}</Alert>}
      {quality && <Stack spacing={1} aria-live="polite">
        <Typography variant="body2" dir="auto">Sample: {quality.message}</Typography>
        <Typography variant="body2" dir="auto">Reply: {quality.reply}</Typography>
        {Object.entries(quality.checks).map(([key, value]) =>
          <Typography key={key} variant="body2">{key}: {value === null ? "Review manually" : value ? "Passed" : "Needs review"}</Typography>)}
        <Typography variant="caption" color="text.secondary">These automated checks use sample data and can miss errors. Verify the reply yourself.</Typography>
      </Stack>}
    </Stack>
  );
}

export function InboxLanguageControls({
  conversationId,
  draft,
  onInsert,
  onAgentLanguage,
  readingLanguage,
}: {
  conversationId: string;
  draft: string;
  onInsert: (text: string) => void;
  onAgentLanguage: (language: string) => void;
  readingLanguage: string;
}) {
  const [mode, setMode] = useState<"preferences" | "preview" | null>(null);
  const [options, setOptions] = useState<LanguageOptions | null>(null);
  const [agentLanguage, setAgentLanguage] = useState(readingLanguage);
  const [preference, setPreference] = useState("");
  const [target, setTarget] = useState("customer");
  const [preview, setPreview] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const path = `/api/v1/conversations/${conversationId}`;

  async function open(next: "preferences" | "preview") {
    setPreview("");
    setError("");
    setMode(next);
    if (options) return;
    setBusy(true);
    try {
      const response = await apiRequest<{ data: LanguageOptions }>(`${path}/language`);
      setOptions(response.data);
      setPreference(response.data.preferredLanguage ?? "");
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Could not load languages.");
    } finally {
      setBusy(false);
    }
  }

  async function savePreference() {
    setError("");
    setBusy(true);
    try {
      const response = await apiRequest<{ data: { preferredLanguage: string | null } }>(`${path}/language`, {
        method: "PUT",
        body: JSON.stringify({ language: preference || null }),
      });
      setOptions((current) => current && { ...current, ...response.data });
      onAgentLanguage(agentLanguage);
      setMode(null);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Could not save language preferences.");
    } finally {
      setBusy(false);
    }
  }

  async function translateDraft() {
    setError("");
    setPreview("");
    setBusy(true);
    try {
      const response = await apiRequest<Translation>(`${path}/translate`, {
        method: "POST",
        body: JSON.stringify({ draft: draft.trim(), target }),
      });
      setPreview(response.data.text);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Could not translate the draft.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <Stack direction="row" sx={{ px: 2, gap: 1, flexWrap: "wrap" }}>
        <Button size="small" onClick={() => open("preferences")}>Languages</Button>
        <Button size="small" disabled={!draft.trim()} onClick={() => open("preview")}>Translate reply</Button>
      </Stack>
      <Dialog open={mode !== null} fullWidth maxWidth="sm" onClose={() => !busy && setMode(null)} aria-labelledby="language-dialog-title">
        <DialogTitle id="language-dialog-title">{mode === "preferences" ? "Conversation languages" : "Translate reply"}</DialogTitle>
        <DialogContent>
          <Stack spacing={2} sx={{ pt: 1 }}>
            {error && <Alert severity="error">{error}</Alert>}
            {busy && <Typography role="status">Working…</Typography>}
            {options && mode === "preferences" && (
              <>
                <TextField select label="Customer preferred language" value={preference} onChange={(event) => setPreference(event.target.value)}>
                  <MenuItem value="">Use conversation language</MenuItem>
                  {Object.entries(options.languages).map(([code, name]) => <MenuItem key={code} value={code}>{name}</MenuItem>)}
                </TextField>
                <TextField select label="Read incoming messages in" value={agentLanguage} onChange={(event) => setAgentLanguage(event.target.value)}>
                  {Object.entries(options.languages).map(([code, name]) => <MenuItem key={code} value={code}>{name}</MenuItem>)}
                </TextField>
                <Typography variant="body2" color="text.secondary">The customer preference is shared with your team. Your reading language applies to this inbox session.</Typography>
              </>
            )}
            {options && mode === "preview" && (
              <>
                <TextField select label="Reply language" value={target} onChange={(event) => { setTarget(event.target.value); setPreview(""); }}>
                  <MenuItem value="customer">Match customer language</MenuItem>
                  {Object.entries(options.languages).map(([code, name]) => <MenuItem key={code} value={code}>{name}</MenuItem>)}
                </TextField>
                <Typography variant="body2" color="text.secondary">Review the translation before replacing your draft.</Typography>
                {preview && <Typography dir="auto" sx={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{preview}</Typography>}
              </>
            )}
          </Stack>
        </DialogContent>
        <DialogActions sx={{ flexWrap: "wrap" }}>
          <Button disabled={busy} onClick={() => setMode(null)}>Close</Button>
          {mode === "preferences" && <Button disabled={busy || !options} onClick={savePreference}>Save languages</Button>}
          {mode === "preview" && (
            <>
              <Button disabled={busy || !options || !draft.trim()} onClick={translateDraft}>Generate preview</Button>
              <Button variant="contained" disabled={busy || !preview} onClick={() => { onInsert(preview); setMode(null); }}>Use in draft</Button>
            </>
          )}
        </DialogActions>
      </Dialog>
    </>
  );
}

export function MessageTranslation({ conversationId, messageId, target }: { conversationId: string; messageId: string; target: string }) {
  const [visible, setVisible] = useState(false);
  const [text, setText] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  async function show() {
    if (visible || text) {
      setVisible(!visible);
      return;
    }

    setError("");
    setBusy(true);
    try {
      const response = await apiRequest<Translation>(`/api/v1/conversations/${conversationId}/translate`, {
        method: "POST",
        body: JSON.stringify({ messageId, target }),
      });
      setText(response.data.text);
      setVisible(true);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Could not translate this message.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <Stack sx={{ mt: 0.5, alignItems: "flex-start" }}>
      <Button size="small" aria-expanded={visible} disabled={busy} onClick={show}>
        {busy ? "Translating…" : visible ? "Hide translation" : "Show translation"}
      </Button>
      <div role="status">
        {visible && <Typography variant="body2" dir="auto" sx={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{text}</Typography>}
        {error && <Typography variant="body2" color="error.main">{error}</Typography>}
      </div>
    </Stack>
  );
}
