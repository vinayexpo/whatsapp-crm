import { Alert, Button, Checkbox, FormControlLabel, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import type { WhatsappTemplate } from "~/data/types";

export type CampaignCheck = {
  counts: Record<string, number>;
  issuePage?: number;
  issuePages?: number;
  rows: { id: string; name: string; channel?: string; language: string | null; reason: string; template: string | null }[];
};

const labels: Record<string, string> = {
  eligible: "Eligible", fallback: "Using fallback", opted_out: "Opted out",
  duplicate: "Duplicate destination", missing_values: "Missing template values",
  missing_language: "Missing language template", missing_destination: "Missing destination",
  sender_mismatch: "Template belongs to another sending number",
  template_unavailable: "Template unavailable", outside_window: "Requires an approved template", excluded: "Excluded by you",
};

export function LanguageTemplateMap({ base, templates, mapping, onMapping, fallback, onFallback }: {
  base: WhatsappTemplate;
  templates: WhatsappTemplate[];
  mapping: Record<string, string>;
  onMapping: (value: Record<string, string>) => void;
  fallback: boolean;
  onFallback: (value: boolean) => void;
}) {
  const locale = (template: WhatsappTemplate) => template.language.toLowerCase().split(/[-_]/)[0];
  const textOnly = (template: WhatsappTemplate) => template.components.every(part => ["BODY", "FOOTER"].includes(part.type));
  if (!textOnly(base)) return null;
  const variants = templates.filter(template =>
    template.id !== base.id && template.status === "approved"
    && template.apiConnectionId === base.apiConnectionId && template.category === base.category && textOnly(template),
  );
  const locales = [...new Set(variants.map(locale))].filter(code => /^[a-z]{2,3}$/.test(code));
  if (!locales.length) return null;

  return (
    <Stack spacing={1.5}>
      <Typography variant="subtitle2">Templates by customer language</Typography>
      <Typography variant="body2" color="text.secondary">
        Pick approved versions with the same numbered variables. The base template covers its own language.
      </Typography>
      {locales.map(code => (
        <TextField key={code} select fullWidth size="small"
          label={new Intl.DisplayNames(["en"], { type: "language" }).of(code) ?? code}
          value={mapping[code] ?? ""}
          onChange={event => {
            const next = { ...mapping };
            if (event.target.value) next[code] = event.target.value;
            else delete next[code];
            onMapping(next);
          }}>
          <MenuItem value="">No mapping</MenuItem>
          {variants.filter(template => locale(template) === code).map(template =>
            <MenuItem value={template.id} key={template.id}>{template.name} ({template.language})</MenuItem>,
          )}
        </TextField>
      ))}
      {Object.keys(mapping).length > 0 &&
        <FormControlLabel control={<Checkbox checked={fallback} onChange={event => onFallback(event.target.checked)} />}
          label="Use the base template when the customer has no matching language" />}
    </Stack>
  );
}

export function CampaignCheckPanel({ result, error, busy, onCheck, onExclude, onEdit }: {
  result: CampaignCheck | null;
  error: string;
  busy: boolean;
  onCheck: (page?: number) => void;
  onExclude: (id: string) => void;
  onEdit: (row: CampaignCheck["rows"][number]) => void;
}) {
  return (
    <Paper variant="outlined" sx={{ p: 2 }}>
      <Stack spacing={1.5}>
        <Typography variant="subtitle2">Check audience before sending</Typography>
        <Typography variant="body2" color="text.secondary">
          Review exclusions here. Audience eligibility is checked again at dispatch.
        </Typography>
        {error && <Alert severity="error">{error}</Alert>}
        <Button variant="outlined" sx={{ alignSelf: "flex-start" }} disabled={busy} onClick={() => onCheck()}>
          {busy ? "Checking audience…" : result ? "Check again" : "Check audience"}
        </Button>
        {result && <>
          <Stack direction="row" sx={{ gap: 1.5, flexWrap: "wrap" }} aria-live="polite">
            {Object.entries(labels).map(([key, label]) => (
              <Typography variant="body2" key={key}>{label}: {result.counts[key] ?? 0}</Typography>
            ))}
          </Stack>
          {!!result.rows.length && <Typography variant="caption">Recipients needing review</Typography>}
          {result.rows.map(row => (
            <Stack key={row.id} direction={{ xs: "column", sm: "row" }} sx={{ justifyContent: "space-between", gap: 0.5 }}>
              <Typography variant="body2">{row.name} · {labels[row.reason]}{row.template ? ` · ${row.template}` : ""}</Typography>
              <Stack direction="row" sx={{ gap: 0.5, flexWrap: "wrap" }}>
                {(["fallback", "missing_language"].includes(row.reason) || (row.reason === "missing_destination" && row.channel === "whatsapp")) &&
                  <Button size="small" onClick={() => onEdit(row)}>Edit contact</Button>}
                {row.reason !== "opted_out" &&
                  <Button size="small" onClick={() => onExclude(row.id)}>{row.reason === "excluded" ? "Restore" : "Exclude"}</Button>}
              </Stack>
            </Stack>
          ))}
          {(result.issuePages ?? 1) > 1 && (
            <Stack direction="row" sx={{ alignItems: "center", flexWrap: "wrap", gap: 1 }}>
              <Button size="small" disabled={busy || (result.issuePage ?? 1) <= 1} onClick={() => onCheck((result.issuePage ?? 1) - 1)}>Previous</Button>
              <Typography variant="caption">Page {result.issuePage} of {result.issuePages}</Typography>
              <Button size="small" disabled={busy || (result.issuePage ?? 1) >= (result.issuePages ?? 1)} onClick={() => onCheck((result.issuePage ?? 1) + 1)}>Next</Button>
            </Stack>
          )}
        </>}
      </Stack>
    </Paper>
  );
}
