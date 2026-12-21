import { useState, type FormEvent } from "react";
import { Alert, Button, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import type { Chatbot, ChatbotChannel } from "~/data/types";
import { apiRequest } from "~/utils/api-client";

import { usePreviewCases, type SavedPreviewCase } from "~/components/common/use-preview-cases";

type BotCase = SavedPreviewCase & { channel: ChatbotChannel; message: string; expected: string };
type Turn = { role: "user" | "assistant"; content: string };
const channelNames = { website: "Website", whatsapp: "WhatsApp", instagram: "Instagram" };

export function ChatbotPreview({ chatbot }: { chatbot: Chatbot }) {
  const [channel, setChannel] = useState<ChatbotChannel | "">(chatbot.channels[0] ?? "");
  const [history, setHistory] = useState<Turn[]>([]);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  const endpoint = "/api/v1/chatbots/" + chatbot.id;
  const saved = usePreviewCases<BotCase>(endpoint + "/preview-cases");
  const [caseName, setCaseName] = useState("");
  const [expected, setExpected] = useState("");
  const [outcomes, setOutcomes] = useState<Record<string, { passed: boolean; reply: string }>>({});
  const [lastInput, setLastInput] = useState("");

  async function saveExample() {
    const input = message.trim() || lastInput;
    if (!channel || !input || !expected.trim() || !caseName.trim()) return;
    if (await saved.change("POST", { name: caseName.trim(), channel, message: input, expected: expected.trim() })) {
      setCaseName("");
      setExpected("");
    }
  }

  async function runExample(example: BotCase) {
    setBusy(true);
    setError("");
    try {
      const { data } = await apiRequest<{ data: { reply: string } }>(endpoint + "/preview", {
        method: "POST",
        body: JSON.stringify({ channel: example.channel, message: example.message }),
      });
      const normalize = (text: string) => text.normalize("NFC").trim().toLowerCase();
      setOutcomes(previous => ({ ...previous, [example.id]: {
        reply: data.reply,
        passed: normalize(data.reply).includes(normalize(example.expected)),
      } }));
    } catch (failure) {
      setOutcomes(previous => ({ ...previous, [example.id]: {
        passed: false,
        reply: failure instanceof Error ? failure.message : "Could not run the test.",
      } }));
    } finally {
      setBusy(false);
    }
  }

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
      setLastInput(input);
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
          setLastInput("");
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
      <Stack spacing={1.5}>
        <Typography variant="subtitle2">Saved chatbot tests</Typography>
        <Typography variant="body2" color="text.secondary">
          Save the current message or your last test message. Each test starts a new conversation and checks for the expected text.
        </Typography>
        {saved.error && <Alert severity="error">{saved.error}</Alert>}
        <TextField size="small" label="Test name" value={caseName} onChange={event => setCaseName(event.target.value.slice(0, 120))} />
        <TextField size="small" label="Expected text in reply" value={expected} onChange={event => setExpected(event.target.value.slice(0, 400))} />
        <Button sx={{ alignSelf: "flex-start" }} disabled={busy || saved.busy || !channel || !(message.trim() || lastInput) || !caseName.trim() || !expected.trim()} onClick={() => void saveExample()}>
          Save chatbot test
        </Button>
        {saved.cases.map(example => (
          <Paper key={example.id} variant="outlined" sx={{ p: 1.5, overflowWrap: "anywhere" }}>
            <Typography variant="subtitle2">{example.name}</Typography>
            <Typography variant="body2" dir="auto">{example.message}</Typography>
            <Typography variant="caption" dir="auto">Expected: {example.expected}</Typography>
            <Stack direction="row" sx={{ flexWrap: "wrap" }}>
              <Button disabled={busy || saved.busy} onClick={() => void runExample(example)}>Run test</Button>
              <Button disabled={busy || saved.busy} onClick={() => void saved.change("DELETE", example.id)}>Delete test</Button>
            </Stack>
            {outcomes[example.id] && (
              <Alert severity={outcomes[example.id].passed ? "success" : "warning"}>
                <strong>{outcomes[example.id].passed ? "Passed" : "Test did not pass"}</strong>
                <Typography variant="body2" dir="auto">{outcomes[example.id].reply}</Typography>
              </Alert>
            )}
          </Paper>
        ))}
      </Stack>
    </Stack>
  );
}
