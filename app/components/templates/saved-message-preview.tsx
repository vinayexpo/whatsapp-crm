import { Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, Paper, Stack, Typography } from "@mui/material";
import type { WhatsappTemplateComponent } from "~/data/types";

function TemplateParts({ parts }: { parts: WhatsappTemplateComponent[] }) {
  return parts.map((part, index) => (
    <Stack key={index} spacing={1}>
      {part.text && <Typography variant={part.type === "FOOTER" ? "caption" : "body2"} dir="auto" sx={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{part.text}</Typography>}
      {part.type === "HEADER" && part.format && part.format !== "TEXT" && (
        <Typography variant="caption" color="text.secondary">{part.format.charAt(0) + part.format.slice(1).toLowerCase()} header</Typography>
      )}
      {part.buttons?.map((button, buttonIndex) => <Chip key={buttonIndex} label={button.text} variant="outlined" sx={{ alignSelf: "flex-start", maxWidth: "100%" }} />)}
      {part.cards?.map((card, cardIndex) => <Paper key={cardIndex} variant="outlined" sx={{ p: 1.5 }}><Stack spacing={1}><TemplateParts parts={card.components} /></Stack></Paper>)}
    </Stack>
  ));
}

export function SavedMessagePreview({ name, body, parts, media, onClose }: {
  name: string;
  body: string;
  parts?: WhatsappTemplateComponent[];
  media?: { url: string; type: "image" | "video" };
  onClose: () => void;
}) {
  return (
    <Dialog open onClose={onClose} fullWidth maxWidth="sm" aria-labelledby="saved-message-preview-title">
      <DialogTitle id="saved-message-preview-title">Preview {name}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          {media && (media.type === "image"
            ? <Box component="img" src={media.url} alt="Saved message attachment" sx={{ maxWidth: "100%", maxHeight: 260, objectFit: "contain" }} />
            : <Box component="video" src={media.url} controls preload="metadata" sx={{ width: "100%", maxHeight: 260 }} />)}
          {!!parts?.length && <TemplateParts parts={parts} />}
          {!parts?.some(part => part.type === "BODY" && part.text) && <Typography dir="auto" sx={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{body}</Typography>}
        </Stack>
      </DialogContent>
      <DialogActions><Button onClick={onClose}>Close</Button></DialogActions>
    </Dialog>
  );
}
