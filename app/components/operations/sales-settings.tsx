import { useState } from "react";
import { Alert, Button, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";
import { useRemote } from "./shared";

const path = "/api/v1/sales-workflow/settings";
type Field = { key: string; label: string; question: string };
const triggers = { quote: "Quote sent and unanswered", booking: "Booking options offered", payment: "Payment request unanswered" } as const;
type Trigger = keyof typeof triggers;
type Rule = { template: string; hours: number };
type Settings = { fields: Field[]; reminders: Partial<Record<Trigger, Rule>>; templates: { uuid: string; name: string; language: string }[] };

export function SalesSettings() {
  const remote = useRemote<Settings>(path);
  const [edited, setEdited] = useState<Pick<Settings, "fields" | "reminders">>();
  const [notice, setNotice] = useState("");
  const state = edited ?? remote.data;
  async function save() {
    setNotice("");
    if (!state) return;
    const result = await remote.act(path, { fields: state.fields, reminders: Object.fromEntries(Object.entries(state.reminders).filter(([, rule]) => rule.template)) }, "PATCH", "Sales workflow saved.");
    if (result) { setEdited(undefined); setNotice("Saved changes apply to future sales conversations."); }
  }
  return <Paper variant="outlined" sx={{ p: 2 }}>
    <Stack spacing={2}>
      <Typography variant="h6">Sales qualification and follow-up</Typography>
      <Typography variant="body2" color="text.secondary">The sales agent collects the fields below in order. Use approved text-only utility templates for reminders to contacts with WhatsApp consent.</Typography>
      {remote.error && <Alert severity="error">{remote.error}</Alert>}
      {notice && <Alert severity="success">{notice}</Alert>}
      {!state ? <Button onClick={() => void remote.load()}>Load sales settings</Button> : <>
        {state.fields.map((field, index) => <Stack key={index} spacing={1} sx={{ p: 1.5, border: "1px solid", borderColor: "divider", borderRadius: 2 }}>
          {(["key", "label", "question"] as const).map(key => <TextField key={key} size="small"
            label={key === "key" ? "Field key (e.g. budget)" : key === "label" ? "CRM label" : "Question asked in chat"}
            value={field[key]} onChange={event => setEdited({ ...state, fields: state.fields.map((item, i) =>
              i === index ? { ...item, [key]: event.target.value } : item) })} />)}
          <Button size="small" sx={{ alignSelf: "flex-start" }} onClick={() => setEdited({ ...state, fields: state.fields.filter((_, i) => i !== index) })}>Remove question</Button>
        </Stack>)}
        <Button sx={{ alignSelf: "flex-start" }} disabled={state.fields.length >= 8}
          onClick={() => setEdited({ ...state, fields: [...state.fields, { key: "", label: "", question: "" }] })}>Add qualification question</Button>
        {Object.entries(triggers).map(([key, label]) => {
          const trigger = key as Trigger;
          const rule = state.reminders[trigger] ?? { template: "", hours: 24 };
          const change = (next: Rule) => setEdited({ ...state, reminders: { ...state.reminders, [trigger]: next } });
          return <Stack key={key} spacing={1}>
            <Typography variant="subtitle2">{label}</Typography>
            <TextField select label="Reminder template" size="small" value={rule.template} onChange={event => change({ ...rule, template: event.target.value })}>
              <MenuItem value="">Disabled</MenuItem>
              {remote.data?.templates.map(t => <MenuItem key={t.uuid} value={t.uuid}>{t.name} ({t.language})</MenuItem>)}
            </TextField>
            {rule.template && <TextField size="small" type="number" label="Wait (hours)" value={rule.hours}
              onChange={event => change({ ...rule, hours: Number(event.target.value) })} />}
          </Stack>;
        })}
        <Button variant="contained" disabled={!edited || remote.busy} sx={{ alignSelf: "flex-start" }} onClick={() => void save()}>Save sales workflow</Button>
      </>}
    </Stack>
  </Paper>;
}
