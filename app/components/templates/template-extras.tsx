import { useState } from "react";
import { Alert, Button, MenuItem, Stack, TextField, Typography } from "@mui/material";
import { apiClient } from "~/utils/api-client";
import type { WhatsappTemplateComponent } from "~/data/types";

export type TemplateExtrasValue = { replies: string[]; phoneText: string; phone: string; cards: { text: string; handle: string; url: string; button: string }[] };
export const emptyExtras = (): TemplateExtrasValue => ({ replies: [], phoneText: "Call us", phone: "", cards: [] });
export function readExtras(components: WhatsappTemplateComponent[] = []): TemplateExtrasValue {
  const buttons = components.find((c) => c.type === "BUTTONS")?.buttons ?? [];
  return { replies: buttons.filter((b) => b.type === "QUICK_REPLY").map((b) => b.text), phone: buttons.find((b) => b.type === "PHONE_NUMBER")?.phone_number ?? "", phoneText: buttons.find((b) => b.type === "PHONE_NUMBER")?.text ?? "Call us", cards: components.find((c) => c.type === "CAROUSEL")?.cards?.map((card) => ({ text: card.components.find((c) => c.type === "BODY")?.text ?? "", handle: card.components.find((c) => c.type === "HEADER")?.example?.header_handle?.[0] ?? "", url: card.components.find((c) => c.type === "BUTTONS")?.buttons?.[0]?.url ?? "", button: card.components.find((c) => c.type === "BUTTONS")?.buttons?.[0]?.text ?? "View product" })) ?? [] };
}
export function extrasInvalid(value: TemplateExtrasValue): boolean {
  return value.replies.some((r) => !r.trim() || r.length > 25) || Boolean(value.phone && (!/^\+[1-9]\d{6,14}$/.test(value.phone) || !value.phoneText.trim())) || (value.cards.length > 0 && (value.cards.length < 2 || value.cards.some((c) => !c.handle || !c.text.trim() || c.text.length > 160 || /\{\{/.test(c.text) || !/^https:\/\//.test(c.url) || /\{\{/.test(c.url) || !c.button.trim() || c.button.length > 25)));
}
export function TemplateExtras({ connectionId, value, onChange }: { connectionId: string; value: TemplateExtrasValue; onChange: (v: TemplateExtrasValue) => void }) {
  const [error, setError] = useState("");
  const [uploading, setUploading] = useState<number | null>(null);
  const patchCard = (index: number, patch: Partial<TemplateExtrasValue["cards"][number]>) => onChange({ ...value, cards: value.cards.map((c, i) => i === index ? { ...c, ...patch } : c) });
  return <Stack spacing={1.5}>
    <Typography variant="subtitle2">Interactive options</Typography>
    <TextField select label="Template layout" value={value.cards.length ? "carousel" : "standard"} onChange={(e) => onChange({ ...value, cards: e.target.value === "carousel" ? [0, 1].map(() => ({ text: "", handle: "", url: "", button: "View product" })) : [] })}><MenuItem value="standard">Standard message</MenuItem><MenuItem value="carousel">Image carousel</MenuItem></TextField>
    {error && <Alert severity="error">{error}</Alert>}
    {value.cards.length ? <>
      <Alert severity="info">Carousel cards replace the main header, footer and buttons. Use 2–10 image cards, each with its own text and a static website button. Campaigns will request a fresh image URL for each card.</Alert>
      {value.cards.map((card, i) => <Stack key={i} spacing={1} sx={{ borderTop: 1, borderColor: "divider", pt: 2 }}>
        <Typography sx={{ fontWeight: 700 }}>Card {i + 1}</Typography><TextField label={`Card ${i + 1} text`} value={card.text} onChange={(e) => patchCard(i, { text: e.target.value })} helperText="Up to 160 characters. Card text is static." />
        <Button component="label" variant="outlined" disabled={uploading !== null}>{uploading === i ? "Uploading…" : card.handle ? "Replace review image" : "Upload review image"}<input hidden type="file" accept="image/jpeg,image/png" onChange={async (e) => { const file = e.target.files?.[0]; if (!file) return; setUploading(i); setError(""); try { const result = await apiClient.uploadTemplateHeaderMedia(connectionId, file); patchCard(i, { handle: result.handle }); } catch (err) { setError(err instanceof Error ? err.message : "Could not upload the review image."); } finally { setUploading(null); } }} /></Button>
        {card.handle && <Typography variant="caption" color="success.main">Review image uploaded</Typography>}
        <TextField label={`Card ${i + 1} button text`} value={card.button} onChange={(e) => patchCard(i, { button: e.target.value })} /><TextField label={`Card ${i + 1} website URL`} value={card.url} onChange={(e) => patchCard(i, { url: e.target.value })} />
        <Button color="error" disabled={value.cards.length <= 2} onClick={() => onChange({ ...value, cards: value.cards.filter((_, j) => i !== j) })}>Remove card</Button>
      </Stack>)}
      <Button disabled={value.cards.length >= 10} onClick={() => onChange({ ...value, cards: [...value.cards, { text: "", handle: "", url: "", button: "View product" }] })}>Add carousel card</Button>
    </> : <>
      {value.replies.map((reply, i) => <Stack key={i} direction="row" spacing={1}><TextField fullWidth size="small" label={`Quick reply ${i + 1}`} value={reply} slotProps={{ htmlInput: { maxLength: 25 } }} onChange={(e) => onChange({ ...value, replies: value.replies.map((r, j) => i === j ? e.target.value : r) })} /><Button color="error" onClick={() => onChange({ ...value, replies: value.replies.filter((_, j) => i !== j) })}>Remove</Button></Stack>)}
      <Button disabled={value.replies.length >= 3} onClick={() => onChange({ ...value, replies: [...value.replies, ""] })}>Add quick reply</Button>
      <TextField label="Call button phone (optional)" value={value.phone} helperText="International format, for example +919876543210." onChange={(e) => onChange({ ...value, phone: e.target.value })} />
      {value.phone && <TextField label="Call button label" value={value.phoneText} onChange={(e) => onChange({ ...value, phoneText: e.target.value })} />}
    </>}
    {extrasInvalid(value) && <Typography variant="caption" color="error">Complete all interactive fields. Use valid international phone numbers and HTTPS links; upload every carousel review image.</Typography>}
  </Stack>;
}

export function carouselComponent(value: TemplateExtrasValue): WhatsappTemplateComponent {
  return { type: "CAROUSEL", cards: value.cards.map((card) => ({ components: [
    { type: "HEADER", format: "IMAGE", example: { header_handle: [card.handle] } },
    { type: "BODY", text: card.text }, { type: "BUTTONS", buttons: [{ type: "URL", text: card.button, url: card.url }] },
  ] })) };
}
