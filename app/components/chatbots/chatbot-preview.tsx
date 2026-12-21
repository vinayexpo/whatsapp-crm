import { useState, type FormEvent } from "react";
import { Alert, Button, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import type { Chatbot, ChatbotChannel } from "~/data/types";
import { apiRequest } from "~/utils/api-client";

type Turn = { role: "user" | "assistant"; content: string };
const channelNames = { website: "Website", whatsapp: "WhatsApp", instagram: "Instagram" };

export function ChatbotPreview({ chatbot }: { chatbot: Chatbot }) {
  const [channel, setChannel] = useState<ChatbotChannel | "">(chatbot.channels[0] ?? "");
  const [history, setHistory] = useState<Turn[]>([]);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  async function testReply(event: FormEvent) {
    event.preventDefault();
    if (busy || !channel || !message.trim()) return;
    const input = message.trim();
    setBusy(true);
    setError("");
    try {
      const { data } = await apiRequest<{ data: { reply: string } }>("/api/v1/chatbots/" + chatbot.id + "/preview", {
        method: "POST",
        body: JSON.stringify({ channel, message: input, history: history.slice(-10) }),
      });
      setHistory(previous => [...previous, { role: "user", content: input }, { role: "assistant", content: data.reply }]);
      setMessage("");
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Could not get a test reply.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <Stack spacing={2} component="form" onSubmit={testReply}>
      <Typography variant="body2" color="text.secondary">Try a message in the language your customers use. The test uses saved chatbot training and company AI settings. Replies stay in this preview.</Typography>
      {!chatbot.channels.length && <Alert severity="info">Enable a channel in Settings to start testing.</Alert>}
      {!!chatbot.channels.length && (
        <TextField select label="Test channel" value={channel} disabled={busy} onChange={event => {
          setChannel(event.target.value as ChatbotChannel);
          setHistory([]);
          setError("");
        }}>
          {chatbot.channels.map(value => <MenuItem key={value} value={value}>{channelNames[value]}</MenuItem>)}
        </TextField>
      )}
      <Stack spacing={1.5} role="log" aria-label="Test conversation">
        {chatbot.welcomeMessage && <Typography dir="auto">{chatbot.welcomeMessage}</Typography>}
        {history.map((turn, index) => (
          <Paper key={index} variant="outlined" sx={{ p: 1.5, alignSelf: turn.role === "user" ? "flex-end" : "stretch", maxWidth: "100%" }}>
            <Typography variant="caption" color="text.secondary">{turn.role === "user" ? "You" : chatbot.name}</Typography>
            <Typography variant="body2" dir="auto" sx={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{turn.content}</Typography>
          </Paper>
        ))}
      </Stack>
      {error && <Alert severity="error">{error}</Alert>}
      <TextField label="Test message" multiline minRows={2} value={message} disabled={busy || !channel}
        onChange={event => setMessage(event.target.value.slice(0, 2000))} />
      <Stack direction="row" sx={{ gap: 1, flexWrap: "wrap" }}>
        <Button type="submit" variant="contained" disabled={busy || !channel || !message.trim()}>{busy ? "Getting reply…" : "Test reply"}</Button>
        <Button disabled={busy || !history.length} onClick={() => { setHistory([]); setError(""); }}>Clear conversation</Button>
      </Stack>
    </Stack>
  );
}
