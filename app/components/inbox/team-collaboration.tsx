import { useEffect, useRef, useState } from "react";
import { Alert, Box, Button, Drawer, MenuItem, Stack, TextField, Typography } from "@mui/material";
import LockOutlined from "@mui/icons-material/LockOutlined";
import { apiRequest } from "~/utils/api-client";
import type { TeamMember } from "~/data/types";

type Note = { id: number; body: string; author: string; mentions: string[]; createdAt: string; canDelete: boolean };
type Collaboration = { notes: Note[]; presence: { id: string; name: string; typing: boolean }[]; waitingSince: string | null; slaMinutes: number };
export function TeamCollaboration({ conversationId, draft, teamMembers }: { conversationId: string; draft: string; teamMembers: TeamMember[] }) {
  const [data, setData] = useState<Collaboration | null>(null);
  const [open, setOpen] = useState(false);
  const [body, setBody] = useState("");
  const [mentions, setMentions] = useState<string[]>([]);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const typingRef = useRef(0);
  useEffect(() => { typingRef.current = draft.trim() ? Date.now() : 0; }, [draft]);
  const path = `/api/v1/conversations/${conversationId}`;
  async function refresh() { const result = await apiRequest<{ data: Collaboration }>(`${path}/collaboration`); setData(result.data); }
  useEffect(() => {
    let cancelled = false;
    setData(null); setBody(""); setMentions([]); setError("");
    async function pulse() {
      if (document.visibilityState === "hidden") return;
      try {
        await apiRequest(`${path}/presence`, { method: "POST", body: JSON.stringify({ typing: Date.now() - typingRef.current < 8000 }) });
        const result = await apiRequest<{ data: Collaboration }>(`${path}/collaboration`);
        if (!cancelled) { setData(result.data); setError(""); }
      } catch { if (!cancelled) setError("Team activity is unavailable. Retry shortly."); }
    }
    void pulse(); const timer = setInterval(pulse, 6000);
    return () => { cancelled = true; clearInterval(timer); void apiRequest(`${path}/presence`, { method: "POST", body: JSON.stringify({ typing: false, leaving: true }) }).catch(() => {}); };
  }, [path]);
  async function addNote() {
    setBusy(true); setError("");
    try { await apiRequest(`${path}/notes`, { method: "POST", body: JSON.stringify({ body, mentions }) }); setBody(""); setMentions([]); await refresh(); }
    catch (e) { setError(e instanceof Error ? e.message : "Could not save the note."); }
    finally { setBusy(false); }
  }
  async function removeNote(id: number) {
    try { await apiRequest(`${path}/notes/${id}`, { method: "DELETE" }); await refresh(); }
    catch (e) { setError(e instanceof Error ? e.message : "Could not remove the note."); }
  }
  const elapsed = data?.waitingSince ? Math.max(0, Math.floor((Date.now() - Date.parse(data.waitingSince)) / 60000)) : null;
  return <>
    <Stack direction="row" useFlexGap sx={{ flexWrap: "wrap", gap: 1, px: 2, py: 0.5, alignItems: "center", borderBottom: 1, borderColor: "divider" }}>
      <Button size="small" startIcon={<LockOutlined fontSize="small" />} onClick={() => setOpen(true)}>Internal notes{data?.notes.length ? ` (${data.notes.length})` : ""}</Button>
      <Typography variant="caption" role="status" color="text.secondary">{data?.presence.map((p) => `${p.name} ${p.typing ? "is typing" : "is viewing"}`).join(" · ") || (error ? "Team activity unavailable" : "No other teammates viewing")}</Typography>
      {elapsed !== null && data && <Typography variant="caption" color={elapsed >= data.slaMinutes ? "error.main" : "text.secondary"}>Waiting {elapsed} min · Target {data.slaMinutes} min</Typography>}
    </Stack>
    <Drawer anchor="right" open={open} onClose={() => setOpen(false)} slotProps={{ paper: { sx: { width: { xs: "100%", sm: 430 }, maxWidth: "100%", p: 3 } } }}>
      <Stack spacing={2} sx={{ minHeight: 0 }}>
        <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between" }}><Typography variant="h6">Internal notes</Typography><Button onClick={() => setOpen(false)}>Close</Button></Stack>
        <Alert severity="info" icon={<LockOutlined />}>Private to your team. These notes are never sent to the customer.</Alert>
        {error && <Alert severity="error">{error}</Alert>}
        <TextField multiline minRows={3} label="Private note" value={body} onChange={(e) => setBody(e.target.value)} />
        <TextField select label="Mention teammates" value={mentions} slotProps={{ select: { multiple: true } }} onChange={(e) => setMentions(typeof e.target.value === "string" ? e.target.value.split(",") : e.target.value)}>
          {teamMembers.map((m) => <MenuItem key={m.id} value={m.id}>@{m.name}</MenuItem>)}
        </TextField>
        <Button variant="contained" disabled={busy || !body.trim()} onClick={addNote}>{busy ? "Saving…" : "Add private note"}</Button>
        {!data?.notes.length && <Typography color="text.secondary">No internal notes yet.</Typography>}
        {data?.notes.map((note) => <Box key={note.id} sx={{ borderTop: 1, borderColor: "divider", pt: 2 }}>
          <Typography variant="subtitle2">{note.author}</Typography><Typography variant="caption" color="text.secondary">{new Date(note.createdAt).toLocaleString()}</Typography>
          <Typography sx={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere", mt: 1 }}>{note.body}</Typography>
          {note.mentions.length > 0 && <Typography variant="caption" color="primary.main">{note.mentions.map((id) => `@${teamMembers.find((m) => m.id === id)?.name ?? "Teammate"}`).join(" ")}</Typography>}
          {note.canDelete && <Button size="small" color="error" onClick={() => removeNote(note.id)}>Delete note</Button>}
        </Box>)}
      </Stack>
    </Drawer>
  </>;
}
