import { useState } from "react";
import { Alert, Button, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";
import { Feedback, formatDate, useRemote } from "./shared";

const path = "/api/v1/workspace-agents";
const actions = ["pass", "handoff", "qualify", "order_status", "manage_appointment", "availability", "no_availability", "catalog_search", "checkout"];
type Step = { message: string; expected: string };
type Scenario = { id: number; name: string; role: string; steps: Step[] };
type Release = { id: number; time: string; roles: string[] };
type Result = { actual: string; passed: boolean; providerAvailable: boolean };

export function AgentReleases({ onRestore }: { onRestore: () => Promise<void> }) {
  const remote = useRemote<{ scenarios: Scenario[]; releases: Release[] }>(path + "/releases");
  const [name, setName] = useState("");
  const [role, setRole] = useState("sales");
  const [steps, setSteps] = useState<Step[]>([{ message: "", expected: "qualify" }]);
  const [results, setResults] = useState<Record<number, Result[]>>({});
  const [running, setRunning] = useState(false);
  const [runError, setRunError] = useState("");
  const [restore, setRestore] = useState<Release>();
  const busy = running || remote.busy;

  async function run(scenario: Scenario) {
    setRunning(true);
    setRunError("");
    setResults(previous => ({ ...previous, [scenario.id]: [] }));
    const history: string[] = [];
    try {
      for (const step of scenario.steps) {
        const { data } = await apiRequest<{ data: Result }>(path + "/scenarios/step", {
          method: "POST", body: JSON.stringify({ role: scenario.role, ...step, history }),
        });
        setResults(previous => ({ ...previous, [scenario.id]: [...previous[scenario.id], data] }));
        history.push(step.message.slice(0, 500));
      }
    } catch (error) {
      setRunError(error instanceof Error ? error.message : "Could not complete the scenario.");
    } finally {
      setRunning(false);
    }
  }

  return <Paper variant="outlined" sx={{ p: 2 }}>
    <Stack spacing={2}>
      <Typography variant="h6">Agent scenarios and release history</Typography>
      <Typography variant="body2" color="text.secondary">Save sample conversations and compare each decision with its expected action. The simulation checks live availability when applicable and sends no replies or bookings.</Typography>
      <Feedback error={remote.error || runError} notice={remote.notice} />
      <TextField size="small" label="Scenario name" value={name} onChange={event => setName(event.target.value.slice(0, 120))} />
      <TextField size="small" select label="Scenario agent" value={role} onChange={event => setRole(event.target.value)}>
        {["sales", "support", "booking", "commerce"].map(value => <MenuItem key={value} value={value}>{value}</MenuItem>)}
      </TextField>
      {steps.map((step, index) => <Stack key={index} direction={{ xs: "column", sm: "row" }} sx={{ gap: 1 }}>
        <TextField fullWidth size="small" label={"Customer message " + (index + 1)} value={step.message}
          onChange={event => setSteps(previous => previous.map((item, offset) => offset === index ? { ...item, message: event.target.value.slice(0, 1000) } : item))} />
        <TextField select size="small" label="Expected action" value={step.expected} sx={{ minWidth: 175 }}
          onChange={event => setSteps(previous => previous.map((item, offset) => offset === index ? { ...item, expected: event.target.value } : item))}>
          {actions.map(action => <MenuItem value={action} key={action}>{action.replaceAll("_", " ")}</MenuItem>)}
        </TextField>
        {steps.length > 1 && <Button onClick={() => setSteps(previous => previous.filter((_, offset) => offset !== index))}>Remove step</Button>}
      </Stack>)}
      <Stack direction="row" sx={{ gap: 1, flexWrap: "wrap" }}>
        <Button disabled={busy || steps.length >= 5} onClick={() => setSteps(previous => [...previous, { message: "", expected: "pass" }])}>Add step</Button>
        <Button variant="outlined" disabled={busy || !name.trim() || steps.some(step => !step.message.trim())}
          onClick={() => void remote.act(path + "/scenarios", { name, role, steps }, "POST", "Scenario saved.").then(result => {
            if (result) { setName(""); setSteps([{ message: "", expected: "pass" }]); }
          })}>Save scenario</Button>
      </Stack>
      {remote.data?.scenarios.map(scenario => <Paper key={scenario.id} variant="outlined" sx={{ p: 1.5 }}>
        <Typography variant="subtitle2">{scenario.name} ({scenario.role})</Typography>
        <Stack direction="row" sx={{ gap: 1 }}>
          <Button disabled={busy} onClick={() => void run(scenario)}>Run scenario</Button>
          <Button disabled={busy} onClick={() => void remote.act(path + "/scenarios/" + scenario.id, undefined, "DELETE", "Scenario deleted.")}>Delete scenario</Button>
        </Stack>
        {scenario.steps.map((step, index) => {
          const result = results[scenario.id]?.[index];
          return <Typography variant="body2" key={index} sx={{ overflowWrap: "anywhere" }}>
            {step.message} / Expected {step.expected.replaceAll("_", " ")}
            {result && (result.providerAvailable ? " / " + (result.passed ? "Passed" : "Failed") + " (" + result.actual.replaceAll("_", " ") + ")" : " / AI provider unavailable")}
          </Typography>;
        })}
      </Paper>)}
      <Typography variant="subtitle2">Published settings history</Typography>
      {remote.data && !remote.data.releases.length && <Typography variant="body2">Save agent settings to start version history.</Typography>}
      {remote.data?.releases.map((release, index) => <Stack key={release.id} direction="row" sx={{ gap: 1, alignItems: "center", justifyContent: "space-between", flexWrap: "wrap" }}>
        <Typography variant="body2">{formatDate(release.time)} / {release.roles.join(", ") || "No chat agents enabled"}</Typography>
        {index === 0 ? <Typography variant="caption">Current version</Typography> : <Button size="small" disabled={busy} onClick={() => setRestore(release)}>Restore this version</Button>}
      </Stack>)}
      {restore && <Alert severity="warning" action={<Stack direction="row">
        <Button size="small" disabled={busy} onClick={() => setRestore(undefined)}>Cancel</Button>
        <Button size="small" disabled={busy} onClick={() => void remote.act(path + "/releases/" + restore.id + "/restore", {}, "POST", "Previous settings restored.")
          .then(async result => { if (result) { setRestore(undefined); await onRestore(); } })}>Restore</Button>
      </Stack>}>Restore the live agent settings from {formatDate(restore.time)}?</Alert>}
    </Stack>
  </Paper>;
}
