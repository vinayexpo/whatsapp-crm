import { useEffect, useState } from "react";
import { Alert, Box, Button, Checkbox, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";

type Field = { name: string; label: string; type: string; required: boolean; options?: string[] };
type Screen = { title: string; fields: Field[] };
type Flow = { id: string; name: string; status: string; definition: Screen[] | null };
const newField = (index: number): Field => ({ name: `field_${index}`, label: "", type: "TextInput", required: true });
export function NativeFormsPanel({ connectionId }: { connectionId: string }) {
  const [flows, setFlows] = useState<Flow[]>([]);
  const [editor, setEditor] = useState<{ id: string; name: string; screens: Screen[] } | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [confirmation, setConfirmation] = useState<{ flow: Flow; action: string } | null>(null);
  async function load() {
    if (!connectionId) { setFlows([]); return; }
    try { const result = await apiRequest<{ data: Flow[] }>(`/api/v1/api-connections/${connectionId}/flows`); setFlows(result.data); }
    catch (e) { setError(e instanceof Error ? e.message : "Could not load forms."); }
  }
  useEffect(() => { setEditor(null); setError(""); void load(); }, [connectionId]);
  async function save() {
    if (!editor) return;
    setBusy(true); setError("");
    try {
      await apiRequest(`/api/v1/api-connections/${connectionId}/native-forms${editor.id ? `/${editor.id}` : ""}`, { method: editor.id ? "PUT" : "POST", body: JSON.stringify({ name: editor.name, screens: editor.screens }) });
      setEditor(null); await load();
    } catch (e) { setError(e instanceof Error ? e.message : "Meta could not validate this form. Refresh and repair its draft."); await load(); }
    finally { setBusy(false); }
  }
  function screenPatch(index: number, patch: Partial<Screen>) { if (editor) setEditor({ ...editor, screens: editor.screens.map((s, i) => i === index ? { ...s, ...patch } : s) }); }
  function fieldPatch(si: number, fi: number, patch: Partial<Field>) { if (editor) screenPatch(si, { fields: editor.screens[si].fields.map((f, i) => i === fi ? { ...f, ...patch } : f) }); }
  return <Paper variant="outlined" sx={{ p: { xs: 2, md: 3 }, mb: 3 }}>
    <Stack spacing={2}>
      <Stack direction="row" useFlexGap sx={{ flexWrap: "wrap", gap: 1, justifyContent: "space-between", alignItems: "center" }}><Box><Typography variant="h6">Native WhatsApp forms</Typography><Typography variant="body2" color="text.secondary">Capture leads, appointments and feedback across screens inside WhatsApp.</Typography></Box><Button variant="outlined" disabled={!connectionId} onClick={() => { setError(""); setEditor({ id: "", name: "", screens: [{ title: "Details", fields: [{ name: "full_name", label: "Full name", type: "TextInput", required: true }] }] }); }}>Create form</Button></Stack>
      {error && <Alert severity="error">{error}</Alert>}
      {flows.length === 0 && <Typography variant="body2" color="text.secondary">No forms for this number. Create a draft or sync existing Flows from Meta.</Typography>}
      {flows.map((flow) => <Box key={flow.id} sx={{ pt: 1.5, borderTop: 1, borderColor: "divider" }}><Typography sx={{ fontWeight: 700 }}>{flow.name}</Typography><Typography variant="body2" color="text.secondary">{flow.status}{flow.definition ? ` · ${flow.definition.length} screens` : " · Managed in Meta"}</Typography><Stack direction="row" useFlexGap sx={{ flexWrap: "wrap", gap: 1 }}>
        {flow.status === "draft" && flow.definition && <Button size="small" onClick={() => setEditor({ id: flow.id, name: flow.name, screens: structuredClone(flow.definition!) })}>Edit form</Button>}
        {flow.status === "draft" && flow.definition && <Button size="small" onClick={() => setConfirmation({ flow, action: "publish" })}>Publish</Button>}
        {flow.status === "published" && <Button size="small" color="warning" onClick={() => setConfirmation({ flow, action: "deprecate" })}>Deprecate</Button>}
        {flow.status === "draft" && <Button size="small" color="error" onClick={() => setConfirmation({ flow, action: "delete" })}>Delete draft</Button>}
      </Stack></Box>)}
      <Typography variant="body2" color="text.secondary">Publish after reviewing every field. Published forms are immutable; create a new form to change them. Choose a published form in an automation's “Send WhatsApp Flow” action, or attach it to an approved template.</Typography>
    </Stack>
    <Dialog open={Boolean(editor)} onClose={() => !busy && setEditor(null)} fullWidth maxWidth="md"><DialogTitle>{editor?.id ? "Edit WhatsApp form" : "Create WhatsApp form"}</DialogTitle><DialogContent dividers><Stack spacing={3} sx={{ pt: 1 }}>
      {error && <Alert severity="error">{error}</Alert>}
      {editor && <><TextField label="Form name" value={editor.name} onChange={(e) => setEditor({ ...editor, name: e.target.value })} />
        {editor.screens.map((screen, si) => <Paper key={si} variant="outlined" sx={{ p: 2 }}><Stack spacing={2}>
          <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "center" }}><Typography sx={{ fontWeight: 700 }}>Screen {si + 1}</Typography><Button color="error" disabled={editor.screens.length === 1} onClick={() => setEditor({ ...editor, screens: editor.screens.filter((_, i) => i !== si) })}>Remove screen</Button></Stack>
          <TextField label="Screen title" value={screen.title} slotProps={{ htmlInput: { maxLength: 30 } }} onChange={(e) => screenPatch(si, { title: e.target.value })} />
          {screen.fields.map((field, fi) => <Stack key={fi} spacing={1.5} sx={{ borderTop: 1, borderColor: "divider", pt: 2 }}>
            <Stack direction={{ xs: "column", sm: "row" }} spacing={2}><TextField fullWidth label="Field label" value={field.label} onChange={(e) => fieldPatch(si, fi, { label: e.target.value })} /><TextField fullWidth label="Unique field key" value={field.name} helperText="Lowercase letters, numbers and underscores." onChange={(e) => fieldPatch(si, fi, { name: e.target.value })} /></Stack>
            <TextField select label="Field type" value={field.type} onChange={(e) => fieldPatch(si, fi, { type: e.target.value })}><MenuItem value="TextInput">Short answer</MenuItem><MenuItem value="TextArea">Long answer</MenuItem><MenuItem value="DatePicker">Date</MenuItem><MenuItem value="Dropdown">Dropdown</MenuItem><MenuItem value="OptIn">Agreement checkbox</MenuItem></TextField>
            {field.type === "Dropdown" && <TextField label="Options (one per line)" multiline minRows={2} value={field.options?.join("\n") ?? ""} onChange={(e) => fieldPatch(si, fi, { options: e.target.value.split("\n") })} />}
            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between" }}><FormControlLabel control={<Checkbox checked={field.required} onChange={(e) => fieldPatch(si, fi, { required: e.target.checked })} />} label="Required" /><Button color="error" disabled={screen.fields.length === 1} onClick={() => screenPatch(si, { fields: screen.fields.filter((_, i) => i !== fi) })}>Remove field</Button></Stack>
          </Stack>)}
          <Button disabled={screen.fields.length >= 8} onClick={() => screenPatch(si, { fields: [...screen.fields, newField(Date.now())] })}>Add field</Button>
        </Stack></Paper>)}
        <Button disabled={editor.screens.length >= 10} onClick={() => setEditor({ ...editor, screens: [...editor.screens, { title: "More details", fields: [newField(Date.now())] }] })}>Add screen</Button>
        <Typography variant="body2" color="text.secondary">Continue carries answers into the next screen. Submit sends the completed form back to the inbox. These forms collect information; appointment availability and inventory are not reserved automatically.</Typography>
      </>}
    </Stack></DialogContent><DialogActions><Button disabled={busy} onClick={() => setEditor(null)}>Cancel</Button><Button variant="contained" disabled={busy || !editor?.name.trim()} onClick={save}>{busy ? "Validating with Meta…" : "Save & validate draft"}</Button></DialogActions></Dialog>
    <Dialog open={Boolean(confirmation)} onClose={() => !busy && setConfirmation(null)}><DialogTitle>{confirmation?.action} {confirmation?.flow.name}?</DialogTitle><DialogContent>{confirmation?.action === "publish" ? "Publishing makes this form available to customers and locks its contents." : "This changes the form in Meta as well as Creative Connects."}{error && <Alert severity="error">{error}</Alert>}</DialogContent><DialogActions><Button disabled={busy} onClick={() => setConfirmation(null)}>Cancel</Button><Button disabled={busy} variant="contained" onClick={async () => { if (!confirmation) return; setBusy(true); setError(""); try { await apiRequest(`/api/v1/native-forms/${confirmation.flow.id}/lifecycle`, { method: "POST", body: JSON.stringify({ action: confirmation.action }) }); setConfirmation(null); await load(); } catch (e) { setError(e instanceof Error ? e.message : "Meta did not confirm the change."); } finally { setBusy(false); } }}>Confirm {confirmation?.action}</Button></DialogActions></Dialog>
  </Paper>;
}
