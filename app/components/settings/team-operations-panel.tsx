import { useEffect, useState } from "react";
import { Alert, Box, Button, Checkbox, Chip, FormControlLabel, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import DeleteOutlineRounded from "@mui/icons-material/DeleteOutlineRounded";
import { apiRequest } from "~/utils/api-client";

type Agent = { id: string; name: string };
type Rule = { field: string; value: string; agents: string[] };
type Settings = { routing: string; agents: string[]; rules: Rule[]; timezone: string; hoursEnabled: boolean; hours: Record<string, { open: string; close: string }>; holidays: string[]; awayMessage: string; slaMinutes: number; messagesPerMinute: number };
type Metric = Agent & { open: number; resolved: number; breached: number; firstResponseMinutes: number | null; resolutionMinutes: number | null };
type Result = { settings: Settings; agents: Agent[]; metrics: Metric[]; suppressedContacts: number };
const days = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];

export function TeamOperationsPanel() {
  const [data, setData] = useState<Result | null>(null);
  const [settings, setSettings] = useState<Settings | null>(null);
  const [error, setError] = useState("");
  const [saved, setSaved] = useState(false);
  const [busy, setBusy] = useState(false);
  async function load() {
    try { const result = await apiRequest<{ data: Result }>("/api/v1/team-operations"); setData(result.data); setSettings(result.data.settings); }
    catch (e) { setError(e instanceof Error ? e.message : "Could not load team operations."); }
  }
  useEffect(() => { void load(); }, []);
  function update(patch: Partial<Settings>) { setSettings((s) => s ? { ...s, ...patch } : s); setSaved(false); }
  async function save() {
    if (!settings) return;
    setBusy(true); setError(""); setSaved(false);
    try { await apiRequest("/api/v1/team-operations", { method: "PUT", body: JSON.stringify({ ...settings, holidays: settings.holidays.map(d => d.trim()).filter(Boolean) }) }); setSaved(true); }
    catch (e) { setError(e instanceof Error ? e.message : "Could not save. Check your settings and retry."); }
    finally { setBusy(false); }
  }
  if (!settings || !data) return error ? <Alert severity="error" action={<Button onClick={load}>Retry</Button>}>{error}</Alert> : <Typography role="status">Loading team operations…</Typography>;
  const agentPicker = (label: string, values: string[], onChange: (values: string[]) => void) => (
    <TextField select fullWidth label={label} value={values} slotProps={{ select: { multiple: true } }} onChange={(e) => onChange(typeof e.target.value === "string" ? e.target.value.split(",") : e.target.value)}>
      {data.agents.map((a) => <MenuItem key={a.id} value={a.id}>{a.name}</MenuItem>)}
    </TextField>
  );
  return <Stack spacing={3}>
    <Box><Typography variant="h6">Team operations</Typography><Typography variant="body2" color="text.secondary">Route new conversations, protect response times and control marketing volume.</Typography></Box>
    {error && <Alert severity="error">{error}</Alert>}{saved && <Alert severity="success">Team operations saved.</Alert>}
    <Stack spacing={2}>
      <Typography variant="subtitle1" sx={{ fontWeight: 700 }}>Assignment</Typography>
      <TextField select label="Automatic assignment" value={settings.routing} onChange={(e) => update({ routing: e.target.value })}>
        <MenuItem value="manual">Manual assignment</MenuItem><MenuItem value="round-robin">Round-robin</MenuItem><MenuItem value="least-busy">Fewest open conversations</MenuItem>
      </TextField>
      {agentPicker("Default agent pool", settings.agents, (agents) => update({ agents }))}
      <Typography variant="body2" color="text.secondary">Only active teammates with reply permission are eligible. Existing assignments stay in place. The first matching rule chooses the agent pool.</Typography>
      {settings.rules.map((rule, index) => <Paper key={index} variant="outlined" sx={{ p: 2 }}><Stack spacing={2}>
        <Stack direction={{ xs: "column", sm: "row" }} spacing={2}>
          <TextField select fullWidth label="Contact field" value={rule.field} onChange={(e) => update({ rules: settings.rules.map((r, i) => i === index ? { ...r, field: e.target.value } : r) })}>
            <MenuItem value="location">Location / city</MenuItem><MenuItem value="tag">Tag (for example VIP)</MenuItem><MenuItem value="pipeline_stage_id">Pipeline stage key</MenuItem>
          </TextField>
          <TextField fullWidth label="Equals" value={rule.value} onChange={(e) => update({ rules: settings.rules.map((r, i) => i === index ? { ...r, value: e.target.value } : r) })} />
        </Stack>
        {agentPicker("Route to agents", rule.agents, (agents) => update({ rules: settings.rules.map((r, i) => i === index ? { ...r, agents } : r) }))}
        <Button startIcon={<DeleteOutlineRounded />} sx={{ alignSelf: "flex-start" }} color="error" onClick={() => update({ rules: settings.rules.filter((_, i) => i !== index) })}>Remove rule</Button>
      </Stack></Paper>)}
      <Button variant="outlined" sx={{ alignSelf: "flex-start" }} onClick={() => update({ rules: [...settings.rules, { field: "tag", value: "", agents: [] }] })}>Add routing rule</Button>
    </Stack>
    <Stack spacing={2}>
      <Typography variant="subtitle1" sx={{ fontWeight: 700 }}>Business hours & holidays</Typography>
      <FormControlLabel control={<Checkbox checked={settings.hoursEnabled} onChange={(e) => update({ hoursEnabled: e.target.checked })} />} label="Send an away reply outside business hours" />
      <TextField label="Time zone" helperText="IANA time zone, for example Asia/Kolkata" value={settings.timezone} onChange={(e) => update({ timezone: e.target.value })} />
      {days.map((day, i) => { const key = String(i + 1); const range = settings.hours[key]; return <Stack key={day} direction={{ xs: "column", sm: "row" }} spacing={1.5} sx={{ alignItems: { sm: "center" } }}>
        <FormControlLabel sx={{ minWidth: 145 }} control={<Checkbox checked={Boolean(range)} onChange={(e) => { const hours = { ...settings.hours }; if (e.target.checked) hours[key] = { open: "09:00", close: "18:00" }; else delete hours[key]; update({ hours }); }} />} label={day} />
        {range && <><TextField type="time" size="small" label={`${day} opening`} value={range.open} slotProps={{ inputLabel: { shrink: true } }} onChange={(e) => update({ hours: { ...settings.hours, [key]: { ...range, open: e.target.value } } })} /><TextField type="time" size="small" label={`${day} closing`} value={range.close} slotProps={{ inputLabel: { shrink: true } }} onChange={(e) => update({ hours: { ...settings.hours, [key]: { ...range, close: e.target.value } } })} /></>}
      </Stack>; })}
      <TextField label="Holidays" helperText="One YYYY-MM-DD date per line. Closed days send the same away reply." multiline minRows={2} value={settings.holidays.join("\n")} onChange={(e) => update({ holidays: e.target.value.split("\n") })} />
      <TextField label="Away reply" multiline minRows={3} value={settings.awayMessage} onChange={(e) => update({ awayMessage: e.target.value })} helperText="At most once per conversation in 12 hours. Incoming messages remain in the inbox." />
    </Stack>
    <Stack spacing={2}>
      <Typography variant="subtitle1" sx={{ fontWeight: 700 }}>SLA & marketing safety</Typography>
      <Stack direction={{ xs: "column", sm: "row" }} spacing={2}>
        <TextField fullWidth type="number" label="Response target (minutes)" value={settings.slaMinutes} onChange={(e) => update({ slaMinutes: Number(e.target.value) })} />
        <TextField fullWidth type="number" label="Campaign messages per minute" value={settings.messagesPerMinute} onChange={(e) => update({ messagesPerMinute: Number(e.target.value) })} />
      </Stack>
      <Typography variant="body2" color="text.secondary">Pacing applies across this company's broadcasts and drip steps. Meta's account limits and quality restrictions still apply. STOP and Unsubscribe suppress marketing automatically; START records a fresh marketing subscription.</Typography>
      <Chip sx={{ alignSelf: "flex-start" }} label={`${data.suppressedContacts} contacts opted out`} />
    </Stack>
    <Button variant="contained" onClick={save} disabled={busy} sx={{ alignSelf: "flex-start" }}>{busy ? "Saving…" : "Save team operations"}</Button>
    <Stack spacing={1.5}>
      <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "center" }}><Typography variant="h6">Agent performance</Typography><Button onClick={load}>Refresh</Button></Stack>
      <Typography variant="body2" color="text.secondary">Lifetime conversation metrics by current assignee. First response starts at the first tracked customer message; resolution starts at conversation creation; automated replies do not count as agent replies. Tracking begins with this update.</Typography>
      {data.metrics.length === 0 && <Alert severity="info">Add active teammates with reply permission to see performance.</Alert>}
      {data.metrics.map((metric) => <Paper key={metric.id} variant="outlined" sx={{ p: 2 }}><Typography sx={{ fontWeight: 700 }}>{metric.name}</Typography><Stack direction="row" useFlexGap sx={{ flexWrap: "wrap", gap: 2, mt: 1 }}>
        <Typography variant="body2">{metric.open} open</Typography><Typography variant="body2">{metric.resolved} resolved</Typography><Typography variant="body2" color={metric.breached ? "error.main" : "text.secondary"}>{metric.breached} past SLA</Typography><Typography variant="body2">First reply: {metric.firstResponseMinutes === null ? "No data" : `${metric.firstResponseMinutes} min`}</Typography><Typography variant="body2">Resolution: {metric.resolutionMinutes === null ? "No data" : `${metric.resolutionMinutes} min`}</Typography>
      </Stack></Paper>)}
    </Stack>
  </Stack>;
}
