import { TemplateExtras, emptyExtras, readExtras, extrasInvalid, carouselComponent } from "./template-extras";
import { useEffect, useState } from "react";
import Dialog from "@mui/material/Dialog";
import DialogTitle from "@mui/material/DialogTitle";
import DialogContent from "@mui/material/DialogContent";
import DialogActions from "@mui/material/DialogActions";
import Stack from "@mui/material/Stack";
import Box from "@mui/material/Box";
import TextField from "@mui/material/TextField";
import MenuItem from "@mui/material/MenuItem";
import Button from "@mui/material/Button";
import Alert from "@mui/material/Alert";
import Typography from "@mui/material/Typography";
import Paper from "@mui/material/Paper";
import Divider from "@mui/material/Divider";
import CircularProgress from "@mui/material/CircularProgress";
import Switch from "@mui/material/Switch";
import FormControlLabel from "@mui/material/FormControlLabel";
import InsertDriveFileRoundedIcon from "@mui/icons-material/InsertDriveFileRounded";
import AutoAwesomeRounded from "@mui/icons-material/AutoAwesomeRounded";
import { TemplateAiPanel } from "./template-ai-panel";
import { apiClient, ApiError } from "~/utils/api-client";
import type { WhatsappTemplate, WhatsappTemplateComponent } from "~/data/types";

interface TemplateBuilderDialogProps {
  open: boolean;
  connectionId: string | null;
  template: WhatsappTemplate | null;
  onClose: () => void;
  onSaved: (template: WhatsappTemplate) => void;
  aiFirst?: boolean;
}

const CATEGORIES = ["utility", "marketing", "authentication"];

type HeaderFormat = "NONE" | "TEXT" | "IMAGE" | "VIDEO" | "DOCUMENT";

const HEADER_ACCEPT: Record<HeaderFormat, string | undefined> = {
  NONE: undefined,
  TEXT: undefined,
  IMAGE: "image/jpeg,image/png",
  VIDEO: "video/mp4",
  DOCUMENT: "application/pdf",
};

export function TemplateBuilderDialog({
  open,
  connectionId,
  template,
  onClose,
  onSaved,
  aiFirst = false,
}: TemplateBuilderDialogProps) {
  const [aiOpen, setAiOpen] = useState(false);
  const [sampleValues, setSampleValues] = useState<Record<string, string>>({});
  const [name, setName] = useState("");
  const [language, setLanguage] = useState("en_US");
  const [category, setCategory] = useState("utility");
  const [headerFormat, setHeaderFormat] = useState<HeaderFormat>("NONE");
  const [headerText, setHeaderText] = useState("");
  const [headerHandle, setHeaderHandle] = useState<string | null>(null);
  const [headerPreviewUrl, setHeaderPreviewUrl] = useState<string | null>(null);
  const [headerFileName, setHeaderFileName] = useState<string | null>(null);
  const [hasExistingMediaHeader, setHasExistingMediaHeader] = useState(false);
  const [uploadingHeader, setUploadingHeader] = useState(false);
  const [bodyText, setBodyText] = useState("");
  const [footerText, setFooterText] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [extras, setExtras] = useState(emptyExtras);
  const [buttonEnabled, setButtonEnabled] = useState(false);
  const [buttonText, setButtonText] = useState("Complete order");
  const [buttonUrl, setButtonUrl] = useState("");
  const [buttonExample, setButtonExample] = useState("");
  const originalButtons = template?.components?.find(c => c.type === "BUTTONS")?.buttons ?? [];
  const preserveButtons = originalButtons.filter(b => b.type === "URL").length > 1 || originalButtons.some(b => !["URL", "QUICK_REPLY", "PHONE_NUMBER"].includes(b.type));

  useEffect(() => {
    if (!open) return;
    setExtras(readExtras(template?.components));
    setAiOpen(aiFirst);
    const button = template?.components?.find(c => c.type === "BUTTONS")?.buttons?.[0];
    setButtonEnabled(button?.type === "URL");
    setButtonText(button?.text ?? "Complete order");
    setButtonUrl(button?.url ?? "");
    setButtonExample(button?.example?.[0] ?? "");
    const existingVariables = Array.from(
      new Set(Array.from((template?.body ?? "").matchAll(/\{\{\s*(\w+)\s*\}\}/g)).map((m) => m[1])),
    );
    const existingExamples = template?.components?.find((c) => c.type === "BODY")?.example?.body_text?.[0] ?? [];
    setSampleValues(Object.fromEntries(existingVariables.map((v, i) => [v, existingExamples[i] ?? ""])));
    if (template) {
      setName(template.name);
      setLanguage(template.language);
      setCategory(template.category);
      setBodyText(template.body);
      const headerComponent = template.components?.find((c) => c.type === "HEADER");
      const format = (headerComponent?.format ?? "NONE") as HeaderFormat;
      setHeaderFormat(headerComponent ? format : "NONE");
      setHeaderText(format === "TEXT" ? (headerComponent?.text ?? "") : "");
      setHeaderHandle(null);
      setHeaderPreviewUrl(null);
      setHeaderFileName(null);
      setHasExistingMediaHeader(
        Boolean(headerComponent && format !== "TEXT" && (headerComponent.example?.header_handle?.length ?? 0) > 0),
      );
      setFooterText(template.components?.find((c) => c.type === "FOOTER")?.text ?? "");
    } else {
      setName("");
      setLanguage("en_US");
      setCategory("utility");
      setHeaderFormat("NONE");
      setHeaderText("");
      setHeaderHandle(null);
      setHeaderPreviewUrl(null);
      setHeaderFileName(null);
      setHasExistingMediaHeader(false);
      setBodyText("");
      setFooterText("");
    }
    setError(null);
  }, [open, template, aiFirst]);

  const variables = Array.from(new Set(Array.from(bodyText.matchAll(/\{\{\s*(\w+)\s*\}\}/g)).map((m) => m[1])));

  function handleHeaderFormatChange(format: HeaderFormat) {
    setHeaderFormat(format);
    setHeaderHandle(null);
    setHeaderPreviewUrl(null);
    setHeaderFileName(null);
    if (format !== "TEXT") setHeaderText("");
    setHasExistingMediaHeader(false);
  }

  async function handleHeaderFileChange(file: File | null) {
    if (!file || !connectionId) return;
    setHeaderFileName(file.name);
    setHeaderPreviewUrl(URL.createObjectURL(file));
    setHeaderHandle(null);
    setUploadingHeader(true);
    setError(null);
    try {
      const { handle } = await apiClient.uploadTemplateHeaderMedia(connectionId, file);
      setHeaderHandle(handle);
      setHasExistingMediaHeader(false);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Failed to upload header media.");
    } finally {
      setUploadingHeader(false);
    }
  }

  function buildComponents() {
    const components: WhatsappTemplateComponent[] = [];
    if (headerFormat === "TEXT" && headerText.trim()) {
      components.push({ type: "HEADER" as const, format: "TEXT" as const, text: headerText.trim() });
    } else if (headerFormat !== "NONE" && headerFormat !== "TEXT" && headerHandle) {
      components.push({
        type: "HEADER" as const,
        format: headerFormat,
        example: { header_handle: [headerHandle] },
      });
    } else if (headerFormat !== "NONE" && headerFormat !== "TEXT" && hasExistingMediaHeader) {
      const existingHeader = template?.components.find((component) => component.type === "HEADER" && component.format === headerFormat);
      if (existingHeader) components.push(existingHeader);
    }
    components.push({
      type: "BODY" as const,
      text: bodyText.trim(),
      ...(variables.length && variables.every((v) => sampleValues[v]?.trim())
        ? { example: { body_text: [variables.map((v) => sampleValues[v].trim())] } }
        : {}),
    });
    if (extras.cards.length) return [...components.filter(c => c.type === "BODY"), carouselComponent(extras)];
    if (footerText.trim()) components.push({ type: "FOOTER" as const, text: footerText.trim() });
    if (preserveButtons) components.push({ type: "BUTTONS", buttons: originalButtons });
    else if (buttonEnabled) components.push({ type: "BUTTONS", buttons: [{ type: "URL", text: buttonText.trim(), url: buttonUrl.trim(), ...(buttonUrl.includes("{{1}}") ? { example: [buttonExample.trim()] } : {}) }] });
    if (!preserveButtons) {
      const more = [...extras.replies.map(text => ({ type: "QUICK_REPLY", text: text.trim() })), ...(extras.phone ? [{ type: "PHONE_NUMBER", text: extras.phoneText.trim(), phone_number: extras.phone }] : [])];
      const buttons = components.find(c => c.type === "BUTTONS");
      if (buttons) buttons.buttons = [...(buttons.buttons ?? []), ...more];
      else if (more.length) components.push({ type: "BUTTONS", buttons: more });
    }
    return components;
  }

  const headerNeedsUpload =
    headerFormat !== "NONE" && headerFormat !== "TEXT" && !headerHandle && !hasExistingMediaHeader;
  const httpsUrl = (value: string) => { try { const u = new URL(value); return u.protocol === "https:" && !u.username && !u.password; } catch { return false; } };
  const buttonInvalid = !preserveButtons && buttonEnabled && (!buttonText.trim() || buttonText.trim().length > 25 || !httpsUrl(buttonUrl) ||
    (/\{\{/.test(buttonUrl) && (!buttonUrl.endsWith("{{1}}") || (buttonUrl.match(/\{\{/g)?.length ?? 0) !== 1 || !httpsUrl(buttonExample))));

  async function handleSave() {
    if (
      (extrasInvalid(extras) || (!extras.cards.length && buttonInvalid)) || !bodyText.trim() ||
      !name.trim() ||
      (!extras.cards.length && headerNeedsUpload) ||
      uploadingHeader ||
      variables.some((v) => !sampleValues[v]?.trim())
    )
      return;
    setSaving(true);
    setError(null);
    try {
      const input = {
        name: name.trim(),
        language,
        category,
        body: bodyText.trim(),
        variables,
        components: buildComponents(),
      };
      const saved = template
        ? await apiClient.updateTemplate(template.id, input)
        : connectionId
          ? await apiClient.createTemplate(connectionId, input)
          : null;
      if (saved) onSaved(saved);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Failed to save template.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog open={open} onClose={onClose} maxWidth="md" fullWidth>
      <DialogTitle>{template ? "Edit draft template" : "New WhatsApp template"}</DialogTitle>
      <DialogContent>
        <Stack direction={{ xs: "column", md: "row" }} spacing={3} sx={{ mt: 1 }}>
          <Stack spacing={2} sx={{ flex: 1.4, minWidth: 0 }}>
            {error && <Alert severity="error">{error}</Alert>}
            <TextField
              label="Template name"
              value={name}
              onChange={(e) => setName(e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, "_"))}
              helperText="Lowercase letters, numbers, underscores only (Meta requirement)"
              fullWidth
            />

            <Stack direction={{ xs: "column", sm: "row" }} spacing={2}>
              <TextField
                select
                label="Language"
                value={language}
                onChange={(e) => setLanguage(e.target.value)}
                sx={{ flex: 1 }}
              >
                <MenuItem value="en_US">English (US)</MenuItem>
                <MenuItem value="en_GB">English (UK)</MenuItem>
                <MenuItem value="es_ES">Spanish</MenuItem>
                <MenuItem value="pt_BR">Portuguese (BR)</MenuItem>
                <MenuItem value="hi_IN">Hindi</MenuItem>
              </TextField>
              <TextField
                select
                label="Category"
                value={category}
                onChange={(e) => setCategory(e.target.value)}
                sx={{ flex: 1 }}
              >
                {CATEGORIES.map((c) => (
                  <MenuItem key={c} value={c}>
                    {c.charAt(0).toUpperCase() + c.slice(1)}
                  </MenuItem>
                ))}
              </TextField>
            </Stack>

            {!template && connectionId && (
              <>
                <Button startIcon={<AutoAwesomeRounded />} onClick={() => setAiOpen((v) => !v)} aria-expanded={aiOpen}>
                  {aiOpen ? "Hide AI assistant" : "Draft with AI"}
                </Button>
                {aiOpen && (
                  <TemplateAiPanel
                    connectionId={connectionId}
                    language={language}
                    category={category}
                    onApply={(draft) => {
                      setName(draft.name);
                      setLanguage(draft.language);
                      setCategory(draft.category);
                      setBodyText(draft.body);
                      setHeaderFormat(draft.headerText ? "TEXT" : "NONE");
                      setHeaderText(draft.headerText);
                      setHeaderHandle(null);
                      setHeaderPreviewUrl(null);
                      setHeaderFileName(null);
                      setHasExistingMediaHeader(false);
                      setFooterText(draft.footerText);
                      setSampleValues(Object.fromEntries(draft.bodyExamples.map((value, i) => [String(i + 1), value])));
                      setAiOpen(false);
                    }}
                  />
                )}
              </>
            )}

            <TextField
              select
              label="Header type"
              value={headerFormat}
              onChange={(e) => handleHeaderFormatChange(e.target.value as HeaderFormat)}
              fullWidth
            >
              <MenuItem value="NONE">None</MenuItem>
              <MenuItem value="TEXT">Text</MenuItem>
              <MenuItem value="IMAGE">Image</MenuItem>
              <MenuItem value="VIDEO">Video</MenuItem>
              <MenuItem value="DOCUMENT">Document</MenuItem>
            </TextField>

            {headerFormat === "TEXT" && (
              <TextField
                label="Header text"
                value={headerText}
                onChange={(e) => setHeaderText(e.target.value)}
                fullWidth
              />
            )}

            {(headerFormat === "IMAGE" || headerFormat === "VIDEO" || headerFormat === "DOCUMENT") && (
              <Stack spacing={1}>
                <Button
                  variant="outlined"
                  component="label"
                  disabled={uploadingHeader || !connectionId}
                  startIcon={uploadingHeader ? <CircularProgress size={16} /> : <InsertDriveFileRoundedIcon />}
                >
                  {uploadingHeader ? "Uploading…" : headerFileName ? "Replace file" : "Upload file"}
                  <input
                    type="file"
                    hidden
                    accept={HEADER_ACCEPT[headerFormat]}
                    onChange={(e) => handleHeaderFileChange(e.target.files?.[0] ?? null)}
                  />
                </Button>
                {hasExistingMediaHeader && !headerFileName && (
                  <Typography variant="caption" sx={{ color: "text.secondary" }}>
                    Media header set (upload a file to replace it).
                  </Typography>
                )}
                {headerFileName && (
                  <Typography variant="caption" sx={{ color: "text.secondary" }}>
                    {headerFileName}
                  </Typography>
                )}
              </Stack>
            )}

            <TextField
              label="Body"
              value={bodyText}
              onChange={(e) => setBodyText(e.target.value)}
              multiline
              minRows={4}
              helperText="Use {{1}}, {{2}}, etc. for variables"
              fullWidth
            />

            <TextField
              label="Footer (optional)"
              value={footerText}
              onChange={(e) => setFooterText(e.target.value)}
              fullWidth
            />
            {preserveButtons ? <Alert severity="info">Existing template buttons are preserved when saving.</Alert> : <Stack spacing={1.5}>
              <FormControlLabel control={<Switch checked={buttonEnabled} onChange={(_, checked) => setButtonEnabled(checked)} />} label="Add a website button" />
              {buttonEnabled && <>
                <TextField fullWidth label="Button text" value={buttonText} onChange={e => setButtonText(e.target.value)} slotProps={{ htmlInput: { maxLength: 25 } }} />
                <TextField fullWidth label="Button URL" value={buttonUrl} onChange={e => setButtonUrl(e.target.value)} helperText="HTTPS only. For recovery or tracked campaigns, use this site's /api/r/{{1}} URL." />
                <Button size="small" sx={{ alignSelf: "start" }} onClick={() => { const origin = window.location.protocol === "https:" ? window.location.origin : "https://creativeconnects.web.id"; setButtonUrl(`${origin}/api/r/{{1}}`); setButtonExample(""); setCategory("marketing"); }}>Use tracked checkout URL</Button>
                {buttonUrl.includes("{{1}}") && <TextField fullWidth label="Example button URL" value={buttonExample} onChange={e => setButtonExample(e.target.value)} helperText="Paste a full tracked link from Analytics for Meta review. The real suffix is supplied when sending." />}
                {buttonInvalid && <Typography variant="body2" color="error">Enter a button label, valid HTTPS URL and a full example for a dynamic URL.</Typography>}
              </>}
            </Stack>}
            {!preserveButtons && <TemplateExtras connectionId={connectionId ?? ""} value={extras} onChange={setExtras} />}
            {variables.length > 0 && (
              <Stack spacing={1.5}>
                <Typography variant="subtitle2">Sample values for Meta review</Typography>
                <Typography variant="caption" color="text.secondary">
                  Use fictional examples. These are not sent as customer messages.
                </Typography>
                {variables.map((v) => (
                  <TextField
                    key={v}
                    label={`Example for {{${v}}}`}
                    value={sampleValues[v] ?? ""}
                    onChange={(e) => setSampleValues((prev) => ({ ...prev, [v]: e.target.value }))}
                    fullWidth
                    required
                    slotProps={{ htmlInput: { maxLength: 200 } }}
                  />
                ))}
              </Stack>
            )}
          </Stack>

          <Stack spacing={1} sx={{ flex: 1, minWidth: 0 }}>
            <Typography variant="subtitle2">Preview</Typography>
            <Paper
              variant="outlined"
              sx={{
                borderRadius: 3,
                p: 2,
                bgcolor: "rgba(37, 211, 102, 0.06)",
                minHeight: 160,
              }}
            >
              <Stack spacing={1}>
                {headerFormat === "TEXT" && headerText.trim() && (
                  <Typography variant="subtitle2" sx={{ fontWeight: 700 }}>
                    {headerText}
                  </Typography>
                )}
                {headerFormat === "IMAGE" && headerPreviewUrl && (
                  <Box
                    component="img"
                    src={headerPreviewUrl}
                    alt="Header preview"
                    sx={{ width: "100%", borderRadius: 2, maxHeight: 160, objectFit: "cover" }}
                  />
                )}
                {headerFormat === "VIDEO" && headerPreviewUrl && (
                  <Box
                    component="video"
                    src={headerPreviewUrl}
                    controls
                    sx={{ width: "100%", borderRadius: 2, maxHeight: 160 }}
                  />
                )}
                {headerFormat === "DOCUMENT" && (headerFileName || hasExistingMediaHeader) && (
                  <Stack direction="row" spacing={1} sx={{ alignItems: "center" }}>
                    <InsertDriveFileRoundedIcon fontSize="small" />
                    <Typography variant="body2">{headerFileName ?? "Document header"}</Typography>
                  </Stack>
                )}
                {(headerFormat === "IMAGE" || headerFormat === "VIDEO") &&
                  !headerPreviewUrl &&
                  hasExistingMediaHeader && (
                    <Typography variant="caption" sx={{ color: "text.secondary" }}>
                      Media header set (change file to replace)
                    </Typography>
                  )}
                <Typography variant="body2" sx={{ whiteSpace: "pre-wrap" }}>
                  {bodyText || "Message body will appear here…"}
                </Typography>
                {footerText.trim() && (
                  <Typography variant="caption" sx={{ color: "text.secondary" }}>
                    {footerText}
                  </Typography>
                )}
              </Stack>
            </Paper>
            {variables.length > 0 && (
              <Typography variant="caption" sx={{ color: "text.secondary" }}>
                Variables detected: {variables.join(", ")}
              </Typography>
            )}
            <Divider sx={{ my: 1 }} />
            <Typography variant="caption" sx={{ color: "text.secondary" }}>
              Drafts are only visible to your team until submitted for Meta review.
            </Typography>
          </Stack>
        </Stack>
      </DialogContent>
      <DialogActions sx={{ px: 3, pb: 2 }}>
        <Button onClick={onClose}>Cancel</Button>
        <Button
          variant="contained"
          onClick={handleSave}
          disabled={
            saving ||
            (!extras.cards.length && buttonInvalid) ||
            uploadingHeader ||
            !name.trim() ||
            !bodyText.trim() ||
            (!extras.cards.length && headerNeedsUpload) ||
            extrasInvalid(extras) || variables.some((v) => !sampleValues[v]?.trim())
          }
        >
          {template ? "Save changes" : "Save draft"}
        </Button>
      </DialogActions>
    </Dialog>
  );
}
