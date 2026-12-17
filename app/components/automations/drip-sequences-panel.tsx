import { useEffect, useState } from "react";
import { Alert, Box, Button, Checkbox, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";
import type { Conversation, WhatsappTemplate } from "~/data/types";

type Step = { delayMinutes: number; templateId: string; variables: Record<string, string>; attachmentUrl?: string; attachmentType?: string };
type Sequence = { uuid: string; name: string; status: string; keyword: string; steps: Step[]; enrollments?: Record<string, number> };
type Enrollment = { id: number; name: string; status: string; stop_reason: string | null; step: number; due_at: string };
const blank = (): Sequence => ({ uuid: "", name: "", status: "draft", keyword: "", steps: [{ delayMinutes: 1440, templateId: "", variables: {} }] });

export function DripSequencesPanel({ conversations }: { conversations: Conversation[] }) {
  const [items, setItems] = useState<Sequence[]>([]);
  const [templates, setTemplates] = useState<WhatsappTemplate[]>([]);
  const [editor, setEditor] = useState<Sequence | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [enrolling, setEnrolling] = useState<Sequence | null>(null);
  const [conversation, setConversation] = useState("");
  const [consent, setConsent] = useState(false);
  const [history, setHistory] = useState<{ sequence: Sequence; rows: Enrollment[] } | null>(null);
  const [deleteTarget, setDeleteTarget] = useState<Sequence | null>(null);
  async function load() {
    try { const result = await apiRequest<{ data: Sequence[] }>("/api/v1/drip-sequences"); setItems(result.data); }
    catch (e) { setError(e instanceof Error ? e.message : "Could not load sequences."); }
    finally { setLoading(false); }
  }
  useEffect(() => { void load(); }, []);
  async function edit(sequence: Sequence) {
    setError("");
    try { const result = await apiRequest<{ data: WhatsappTemplate[] }>("/api/v1/drip-templates"); setTemplates(result.data.filter((t) => t.status === "approved")); setEditor(structuredClone(sequence)); }
    catch (e) { setError(e instanceof Error ? e.message : "Could not load templates."); }
  }
  async function mutate(path: string, method: string, payload?: unknown) {
    setBusy(true); setError("");
    try { await apiRequest(path, { method, ...(payload !== undefined ? { body: JSON.stringify(payload) } : {}) }); await load(); return true; }
    catch (e) { setError(e instanceof Error ? e.message : "Could not save this change."); return false; }
    finally { setBusy(false); }
  }
  async function showHistory(sequence: Sequence) {
    try { const result = await apiRequest<{ data: Enrollment[] }>(`/api/v1/drip-sequences/${sequence.uuid}/enrollments`); setHistory({ sequence, rows: result.data }); }
    catch (e) { setError(e instanceof Error ? e.message : "Could not load enrollments."); }
  }
  function patchStep(index: number, patch: Partial<Step>) { if (editor) setEditor({ ...editor, steps: editor.steps.map((s, i) => i === index ? { ...s, ...patch } : s) }); }
  return <Paper variant="outlined" sx={{ p: { xs: 2, md: 3 }, mb: 3 }}>
    <Stack spacing={2}>
      <Stack direction="row" useFlexGap sx={{ flexWrap: "wrap", gap: 2, justifyContent: "space-between", alignItems: "center" }}><Box><Typography variant="h6">Drip sequences</Typography><Typography variant="body2" color="text.secondary">Timed WhatsApp follow-ups that stop when a customer replies, purchases or opts out.</Typography></Box><Button variant="outlined" onClick={() => edit(blank())}>New sequence</Button></Stack>
      {error && <Alert severity="error">{error}</Alert>}
      {loading ? <Typography role="status">Loading sequences…</Typography> : items.length === 0 && <Typography color="text.secondary">Create a sequence with approved templates, then enroll contacts who consented to WhatsApp marketing.</Typography>}
      {items.map((sequence) => <Box key={sequence.uuid} sx={{ borderTop: 1, borderColor: "divider", pt: 2 }}>
        <Typography sx={{ fontWeight: 700 }}>{sequence.name}</Typography><Typography variant="body2" color="text.secondary">{sequence.status} · {sequence.steps.length} steps · {sequence.enrollments?.active ?? 0} active · {sequence.enrollments?.completed ?? 0} completed · {sequence.enrollments?.stopped ?? 0} stopped</Typography>
        <Stack direction="row" useFlexGap sx={{ flexWrap: "wrap", gap: 1, mt: 1 }}><Button size="small" onClick={() => edit(sequence)}>Edit</Button><Button size="small" disabled={sequence.status !== "active"} onClick={() => { setEnrolling(sequence); setConsent(false); setConversation(""); }}>Enroll contact</Button><Button size="small" onClick={() => showHistory(sequence)}>Activity</Button><Button size="small" disabled={busy || !sequence.enrollments?.active} onClick={() => mutate(`/api/v1/drip-sequences/${sequence.uuid}/stop`, "POST")}>Stop enrollments</Button><Button size="small" color="error" onClick={() => setDeleteTarget(sequence)}>Delete</Button></Stack>
      </Box>)}
    </Stack>
    <Dialog open={Boolean(editor)} onClose={() => !busy && setEditor(null)} fullWidth maxWidth="md">
      <DialogTitle>{editor?.uuid ? "Edit drip sequence" : "New drip sequence"}</DialogTitle>
      <DialogContent dividers><Stack spacing={2} sx={{ pt: 1 }}>
        {error && <Alert severity="error">{error}</Alert>}
        <Alert severity="info">Delays start after enrollment or the preceding successful send. Each step uses an approved WhatsApp template, including outside the 24-hour window. Existing enrollments cannot be restarted.</Alert>
        {editor && <>
          <TextField label="Sequence name" value={editor.name} onChange={(e) => setEditor({ ...editor, name: e.target.value })} />
          <Stack direction={{ xs: "column", sm: "row" }} spacing={2}><TextField fullWidth select label="Status" value={editor.status} onChange={(e) => setEditor({ ...editor, status: e.target.value })}><MenuItem value="draft">Draft</MenuItem><MenuItem value="active">Active</MenuItem><MenuItem value="paused">Paused</MenuItem></TextField><TextField fullWidth label="Enrollment keyword (optional)" value={editor.keyword ?? ""} onChange={(e) => setEditor({ ...editor, keyword: e.target.value })} helperText="Exact match. Contact must already have marketing consent." /></Stack>
          {editor.steps.map((step, index) => { const template = templates.find((t) => t.id === step.templateId); const keys = [...new Set(template?.body.match(/\{\{\s*\w+\s*\}\}/g)?.map((s) => s.replace(/[{}\s]/g, "")) ?? [])]; return <Paper key={index} variant="outlined" sx={{ p: 2 }}><Stack spacing={2}>
            <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "center" }}><Typography sx={{ fontWeight: 700 }}>Step {index + 1}</Typography><Button color="error" disabled={editor.steps.length === 1} onClick={() => setEditor({ ...editor, steps: editor.steps.filter((_, i) => i !== index) })}>Remove step</Button></Stack>
            <TextField type="number" label="Wait (minutes)" value={step.delayMinutes} helperText="1,440 minutes = 1 day; 4,320 = 3 days; 10,080 = 7 days." onChange={(e) => patchStep(index, { delayMinutes: Number(e.target.value) })} />
            <TextField select label="Approved template" value={step.templateId} onChange={(e) => patchStep(index, { templateId: e.target.value, variables: {} })}>{templates.map((t) => <MenuItem key={t.id} value={t.id}>{t.name} · {t.language}</MenuItem>)}</TextField>
            {template && <Typography variant="body2" sx={{ whiteSpace: "pre-wrap" }}>{template.body}</Typography>}
            {keys.map((key) => <TextField key={key} label={`Variable ${key}`} value={step.variables[key] ?? ""} onChange={(e) => patchStep(index, { variables: { ...step.variables, [key]: e.target.value } })} />)}
            {template?.components.find(c => c.type === "CAROUSEL")?.cards?.map((_, ci) => <TextField key={`card-${ci}`} label={`Card ${ci + 1} image URL`} value={step.variables[`card_${ci}_media`] ?? ""} onChange={(e) => patchStep(index, { variables: { ...step.variables, [`card_${ci}_media`]: e.target.value } })} helperText="Public HTTPS image for delivery." />)}
            {template?.components.find(c => c.type === "BUTTONS")?.buttons?.map((button, bi) => button.type === "URL" && button.url?.includes("{{1}}") ? <TextField key={`button-${bi}`} label={`Website button ${bi + 1} URL suffix`} value={step.variables[`button_${bi}`] ?? ""} onChange={(e) => patchStep(index, { variables: { ...step.variables, [`button_${bi}`]: e.target.value } })} /> : null)}
            <TextField label="Header media URL (if required)" value={step.attachmentUrl ?? ""} onChange={(e) => patchStep(index, { attachmentUrl: e.target.value })} helperText="Public HTTPS image, video or document for a media-header template." />
          </Stack></Paper>; })}
          <Button onClick={() => setEditor({ ...editor, steps: [...editor.steps, { delayMinutes: 1440, templateId: "", variables: {} }] })}>Add step</Button>
        </>}
      </Stack></DialogContent>
      <DialogActions><Button onClick={() => setEditor(null)} disabled={busy}>Cancel</Button><Button variant="contained" disabled={busy || !editor?.name.trim() || editor.steps.some((s) => !s.templateId || s.delayMinutes < 1)} onClick={async () => { if (editor && await mutate(`/api/v1/drip-sequences${editor.uuid ? `/${editor.uuid}` : ""}`, editor.uuid ? "PUT" : "POST", editor)) setEditor(null); }}>{busy ? "Saving…" : "Save sequence"}</Button></DialogActions>
    </Dialog>
    <Dialog open={Boolean(enrolling)} onClose={() => setEnrolling(null)} fullWidth maxWidth="sm"><DialogTitle>Enroll contact</DialogTitle><DialogContent><Stack spacing={2} sx={{ pt: 1 }}>{error && <Alert severity="error">{error}</Alert>}<TextField select label="WhatsApp conversation" value={conversation} onChange={(e) => setConversation(e.target.value)}>{conversations.filter((c) => c.channel === "whatsapp").map((c) => <MenuItem key={c.id} value={c.id}>{c.contact?.name ?? c.id}</MenuItem>)}</TextField><Typography variant="body2">The list contains conversations currently loaded in your workspace. STOP recipients cannot be enrolled.</Typography><FormControlLabel control={<Checkbox checked={consent} onChange={(e) => setConsent(e.target.checked)} />} label="I confirm this customer explicitly agreed to receive WhatsApp marketing follow-ups." /></Stack></DialogContent><DialogActions><Button onClick={() => setEnrolling(null)}>Cancel</Button><Button variant="contained" disabled={!conversation || !consent || busy} onClick={async () => { if (enrolling && await mutate(`/api/v1/drip-sequences/${enrolling.uuid}/enrollments`, "POST", { conversationId: conversation, consentConfirmed: consent })) setEnrolling(null); }}>Enroll once</Button></DialogActions></Dialog>
    <Dialog open={Boolean(history)} onClose={() => setHistory(null)} fullWidth><DialogTitle>{history?.sequence.name} activity</DialogTitle><DialogContent><Stack spacing={2}>{history?.rows.length === 0 && <Typography>No enrollments yet.</Typography>}{history?.rows.map((row) => <Box key={row.id}><Typography sx={{ fontWeight: 700 }}>{row.name}</Typography><Typography variant="body2">{row.status} · Step {row.step + 1}{row.stop_reason ? ` · ${row.stop_reason}` : ""}</Typography></Box>)}</Stack></DialogContent><DialogActions><Button onClick={() => setHistory(null)}>Close</Button></DialogActions></Dialog>
    <Dialog open={Boolean(deleteTarget)} onClose={() => setDeleteTarget(null)}><DialogTitle>Delete {deleteTarget?.name}?</DialogTitle><DialogContent>Stop all active enrollments first. Deleting a sequence removes its enrollment history.</DialogContent><DialogActions><Button onClick={() => setDeleteTarget(null)}>Cancel</Button><Button color="error" disabled={busy} onClick={async () => { if (deleteTarget && await mutate(`/api/v1/drip-sequences/${deleteTarget.uuid}`, "DELETE")) setDeleteTarget(null); }}>Delete sequence</Button></DialogActions></Dialog>
  </Paper>;
}
