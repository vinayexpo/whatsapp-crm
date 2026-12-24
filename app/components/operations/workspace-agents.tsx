import { useEffect, useState } from "react";
import { Alert, Button, Checkbox, Chip, FormControlLabel, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import { Link } from "react-router";
import { apiRequest } from "~/utils/api-client";
import { SalesSettings } from "./sales-settings";
import { AgentReleases } from "./agent-releases";

const endpoint = "/api/v1/workspace-agents";
const roles = {
  sales: "Qualify enquiries and create a sales follow-up",
  support: "Look up orders and share booking management links",
  booking: "Offer live slots and reserve after confirmation",
  commerce: "Find catalog products, checkout links and order status",
} as const;
type Role = keyof typeof roles;
type Settings = { roles: Role[]; channels: string[]; owner: string | null; stage: string | null; voiceContext: boolean };
type Overview = {
  settings: Settings;
  owners: { id: string; name: string }[];
  counts: { action: string; outcome: string; total: number }[];
  runs: { id: number; contact: string; action: string; outcome: string; created_at: string }[];
  segments: { uuid: string; name: string }[];
  stages: { id: string; name: string }[];
  templates: { uuid: string; name: string; language: string }[];
};
const languages = { en_US: "English (US)", hi_IN: "Hindi", te: "Telugu", ta: "Tamil", kn: "Kannada", ml: "Malayalam", es_ES: "Spanish", pt_BR: "Portuguese" };

export function WorkspaceAgentsPanel() {
  const [overview, setOverview] = useState<Overview>();
  const [settings, setSettings] = useState<Settings>({ roles: [], channels: [], owner: null, stage: null, voiceContext: false });
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [role, setRole] = useState<Role>("sales");
  const [sample, setSample] = useState("");
  const [context, setContext] = useState("");
  const [preview, setPreview] = useState<{ action: string; query?: string; date?: string; service?: string; providerUnavailable?: boolean }>();
  const [brief, setBrief] = useState("");
  const [segment, setSegment] = useState("");
  const [template, setTemplate] = useState("");
  const [audienceReason, setAudienceReason] = useState("");
  const [preflight, setPreflight] = useState<Record<string, number>>();
  const [selectedLanguages, setSelectedLanguages] = useState(["en_US"]);
  const [drafts, setDrafts] = useState<{ name: string; language: string; body: string }[]>([]);
  const request = async <T,>(path: string, method = "GET", body?: object) =>
    (await apiRequest<{ data: T }>(endpoint + path, { method, ...(body ? { body: JSON.stringify(body) } : {}) })).data;

  async function act(action: () => Promise<void>) {
    setBusy(true);
    setError("");
    setNotice("");
    try { await action(); }
    catch (failure) { setError(failure instanceof Error ? failure.message : "Unable to complete the request."); }
    finally { setBusy(false); }
  }

  function update(data: Overview) {
    setOverview(data);
    setSettings(data.settings);
  }

  useEffect(() => {
    void act(async () => update(await request<Overview>("")));
  }, []);

  const toggle = <T,>(list: T[], item: T) => list.includes(item) ? list.filter(value => value !== item) : [...list, item];

  return (
    <Stack spacing={2.5}>
      {error && <Alert severity="error">{error}</Alert>}
      {notice && <Alert severity="success">{notice}</Alert>}
      <Paper variant="outlined" sx={{ p: 2 }}>
        <Stack spacing={1}>
          <Typography variant="h6">Customer-facing agents</Typography>
          <Typography variant="body2" color="text.secondary">
            Choose what agents can do and where they can reply. Matched commerce, menu and keyword flows run first. A handoff pauses agent replies in that conversation.
          </Typography>
          {Object.entries(roles).map(([key, label]) => (
            <FormControlLabel key={key} label={label} control={<Checkbox checked={settings.roles.includes(key as Role)}
              onChange={() => setSettings(previous => ({ ...previous, roles: toggle(previous.roles, key as Role) }))} />} />
          ))}
          <Stack direction="row" sx={{ flexWrap: "wrap" }}>
            {["whatsapp", "instagram"].map(channel => (
              <FormControlLabel key={channel} label={channel === "whatsapp" ? "WhatsApp" : "Instagram"} control={<Checkbox
                checked={settings.channels.includes(channel)}
                onChange={() => setSettings(previous => ({ ...previous, channels: toggle(previous.channels, channel) }))} />} />
            ))}
          </Stack>
          <FormControlLabel label="Share recent WhatsApp chat context with WhatsApp AI callers"
            control={<Checkbox checked={settings.voiceContext} onChange={event => setSettings(previous => ({ ...previous, voiceContext: event.target.checked }))} />} />
          <TextField select label="Handoff owner" value={settings.owner ?? ""}
            onChange={event => setSettings(previous => ({ ...previous, owner: event.target.value || null }))}>
            <MenuItem value="">Choose a team member</MenuItem>
            {overview?.owners.map(owner => <MenuItem key={owner.id} value={owner.id}>{owner.name}</MenuItem>)}
          </TextField>
          {settings.roles.includes("sales") && <TextField select label="Qualified lead stage (optional)"
            value={settings.stage ?? ""} onChange={event => setSettings(previous => ({ ...previous, stage: event.target.value || null }))}>
            <MenuItem value="">Keep the current stage</MenuItem>
            {overview?.stages.map(stage => <MenuItem key={stage.id} value={stage.id}>{stage.name}</MenuItem>)}
          </TextField>}
          <Button variant="contained" sx={{ alignSelf: "flex-start" }} disabled={busy || !overview || Boolean((settings.roles.length && !settings.channels.length) || ((settings.roles.length || settings.voiceContext) && !settings.owner))}
            onClick={() => void act(async () => { update(await request<Overview>("", "PATCH", settings)); setNotice("Agent settings saved."); })}>
            Save agents
          </Button>
        </Stack>
      </Paper>
      <Paper variant="outlined" sx={{ p: 2 }}>
        <Stack spacing={1.5}>
          <Typography variant="h6">Test an agent decision</Typography>
          <TextField select label="Agent" value={role} onChange={event => { setRole(event.target.value as Role); setPreview(undefined); }}>
            {Object.keys(roles).map(key => <MenuItem key={key} value={key} sx={{ textTransform: "capitalize" }}>{key}</MenuItem>)}
          </TextField>
          <TextField label="Earlier messages (optional)" multiline value={context} onChange={event => setContext(event.target.value.slice(0, 2500))}
            helperText="Enter up to five earlier messages, one per line." />
          <TextField label="Customer message" multiline minRows={2} value={sample} onChange={event => setSample(event.target.value.slice(0, 2000))} />
          <Button variant="outlined" disabled={busy || !sample.trim()} sx={{ alignSelf: "flex-start" }}
            onClick={() => void act(async () => {
              setPreview(undefined);
              setPreview(await request<typeof preview>("/preview", "POST", {
                role, message: sample, history: context.split("\n").filter(Boolean).slice(-5).map(line => line.slice(0, 500)),
              }));
            })}>
            Preview decision
          </Button>
          {preview && <Alert severity={preview.providerUnavailable ? "warning" : "info"}>
            {preview.providerUnavailable ? "The AI provider was unavailable or an AI budget limit was reached."
              : [preview.action.replaceAll("_", " "), preview.query, preview.service, preview.date].filter(Boolean).join(" ? ")}
          </Alert>}
        </Stack>
      </Paper>
      <Paper variant="outlined" sx={{ p: 2 }}>
        <Stack spacing={1.5}>
          <Typography variant="h6">Marketing assistant</Typography>
          <Typography variant="body2" color="text.secondary">Draft variants for an audience. Review and submit templates in Templates, then check the audience in Campaigns before sending.</Typography>
          <TextField select label="Customer segment (optional)" value={segment} onChange={event => { setSegment(event.target.value); setPreflight(undefined); }}>
            <MenuItem value="">No segment selected</MenuItem>
            {overview?.segments.map(item => <MenuItem key={item.uuid} value={item.uuid}>{item.name}</MenuItem>)}
          </TextField>
          {audienceReason && <Alert severity="info">{audienceReason}</Alert>}
          <TextField label="Campaign brief" multiline minRows={2} value={brief} onChange={event => setBrief(event.target.value.slice(0, 4000))} />
          <Stack direction="row" sx={{ flexWrap: "wrap" }}>
            {Object.entries(languages).map(([key, label]) => <FormControlLabel key={key} label={label} control={<Checkbox
              checked={selectedLanguages.includes(key)} disabled={selectedLanguages.length === 3 && !selectedLanguages.includes(key)}
              onChange={() => setSelectedLanguages(previous => toggle(previous, key))} />} />)}
          </Stack>
          <Stack direction="row" sx={{ gap: 1, flexWrap: "wrap" }}>
            <Button variant="outlined" disabled={busy || brief.trim().length < 15 || !selectedLanguages.length}
              onClick={() => void act(async () => {
                setDrafts([]);
                for (const language of selectedLanguages) {
                  const result = await request<{ proposals: typeof drafts }>("/marketing", "POST", { brief, segment: segment || null, languages: [language] });
                  setDrafts(current => [...current, ...result.proposals]);
                }
              })}>Draft templates</Button>
            <Button disabled={busy || brief.trim().length < 15 || !overview?.segments.length}
              onClick={() => void act(async () => {
                setPreflight(undefined);
                setAudienceReason("");
                const result = await request<{ id: string | null; reason: string }>("/suggest-audience", "POST", { brief });
                if (result.id) setSegment(result.id);
                setAudienceReason(result.reason);
              })}>Suggest audience</Button>
            <Button component={Link} to="/templates">Open Templates</Button>
            <Button component={Link} to="/campaigns">Open Campaigns</Button>
          </Stack>
          <TextField select label="Approved template for audience check" value={template}
            onChange={event => { setTemplate(event.target.value); setPreflight(undefined); }}>
            <MenuItem value="">Select a template</MenuItem>
            {overview?.templates.map(item => <MenuItem key={item.uuid} value={item.uuid}>{item.name} ({item.language})</MenuItem>)}
          </TextField>
          <Button variant="outlined" sx={{ alignSelf: "flex-start" }} disabled={busy || !segment || !template}
            onClick={() => void act(async () => {
              setPreflight(undefined);
              const { data } = await apiRequest<{ data: { counts: Record<string, number> } }>("/api/v1/campaigns/preflight", {
                method: "POST", body: JSON.stringify({ channel: "whatsapp", segmentId: segment, templateId: template }),
              });
              setPreflight(data.counts);
            })}>Check audience</Button>
          {preflight && <Alert severity="info">Eligible {preflight.eligible ?? 0} of {preflight.total ?? 0}.
            {Object.entries(preflight).filter(([key, value]) => value && !["eligible", "total"].includes(key))
              .map(([key, value]) => " " + key.replaceAll("_", " ") + " " + value + ".")}
            {" "}Set template values and review individual exclusions in Campaigns.
          </Alert>}
          {drafts.map(draft => <Paper key={draft.language} variant="outlined" sx={{ p: 1.5 }}>
            <Typography variant="subtitle2">{draft.name} ({draft.language})</Typography>
            <Typography variant="body2" dir="auto" sx={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{draft.body}</Typography>
          </Paper>)}
        </Stack>
      </Paper>
      <SalesSettings />
      <AgentReleases key={JSON.stringify(overview?.settings ?? {})} onRestore={async () => update(await request<Overview>(""))} />
      <Paper variant="outlined" sx={{ p: 2 }}>
        <Stack spacing={1}>
          <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "center" }}>
            <Typography variant="h6">Agent activity</Typography>
            <Button disabled={busy} onClick={() => void act(async () => setOverview(await request<Overview>("")))}>Refresh</Button>
          </Stack>
          <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1 }}>
            {overview?.counts.map(row => <Chip key={row.action + row.outcome} label={row.action.replaceAll("_", " ") + " ? " + row.outcome + " ? " + row.total} />)}
          </Stack>
          {overview && !overview.runs.length && <Typography variant="body2" color="text.secondary">No agent activity yet.</Typography>}
          {overview?.runs.map(run => <Typography variant="body2" key={run.id}>
            {run.action.replaceAll("_", " ")} ? {run.outcome} ? {new Date(run.created_at).toLocaleString()}{" "}
            <Link to={"/inbox?contactId=" + encodeURIComponent(run.contact)}>Open Inbox</Link>
          </Typography>)}
        </Stack>
      </Paper>
    </Stack>
  );
}
