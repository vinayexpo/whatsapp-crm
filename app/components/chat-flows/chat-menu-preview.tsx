import { useState } from "react";
import { Alert, Box, Button, Paper, Stack, TextField, Typography } from "@mui/material";
import type { ChatMenuFlow, ChatMenuFlowButton } from "~/data/types";

import { usePreviewCases, type SavedPreviewCase } from "~/components/common/use-preview-cases";

type MenuCase = SavedPreviewCase & { steps: string[]; expectedNode: string; expected: string | null };

export function ChatMenuPreview({ flow }: { flow: ChatMenuFlow }) {
  const start = { nodeId: flow.entryNodeId, choice: "", buttonId: "" };
  const [path, setPath] = useState([start]);
  const saved = usePreviewCases<MenuCase>("/api/v1/chat-menu-flows/" + flow.id + "/preview-cases");
  const [caseName, setCaseName] = useState("");
  const [outcomes, setOutcomes] = useState<Record<string, { passed: boolean; detail: string }>>({});
  const [showList, setShowList] = useState(false);
  const current = path[path.length - 1];
  const node = flow.nodes.find(item => item.id === current.nodeId);
  const list = node && (node.renderAs === "list" || node.buttons.length > 3);
  const follow = (button: ChatMenuFlowButton, label: string) => {
    setPath(previous => [...previous, { nodeId: button.nextNodeId, choice: label, buttonId: node?.type === "condition" ? "condition:" + node.buttons.indexOf(button) : button.id }]);
    setShowList(false);
  };

  async function savePath() {
    if (!node || !caseName.trim()) return;
    if (await saved.change("POST", {
      name: caseName.trim(),
      steps: path.slice(1).map(step => step.buttonId),
      expectedNode: node.id,
      expected: node.message.trim() || null,
    })) setCaseName("");
  }

  function runPath(example: MenuCase) {
    const replay = [start];
    let currentNode = flow.nodes.find(item => item.id === start.nodeId);
    for (const buttonId of example.steps) {
      const index = currentNode?.type === "condition" && /^condition:[01]$/.test(buttonId)
        ? Number(buttonId.slice(-1))
        : currentNode?.buttons.findIndex(button => button.id === buttonId) ?? -1;
      const button = currentNode?.buttons[index];
      if (!button) {
        setOutcomes(previous => ({ ...previous, [example.id]: { passed: false, detail: "A saved choice is missing from this branch." } }));
        return;
      }
      const choice = currentNode?.type === "condition" ? (index === 0 ? "Matches" : "Does not match") : button.label;
      replay.push({ nodeId: button.nextNodeId, choice, buttonId });
      currentNode = flow.nodes.find(item => item.id === button.nextNodeId);
    }
    const passed = Boolean(currentNode && currentNode.id === example.expectedNode && currentNode.message.trim() === (example.expected ?? ""));
    setPath(replay);
    setShowList(false);
    setOutcomes(previous => ({ ...previous, [example.id]: {
      passed,
      detail: passed ? "The saved choices reached the expected step and message." : "The destination step or its message changed.",
    } }));
  }

  return (
    <Stack spacing={2}>
      <Typography variant="body2" color="text.secondary">Walk through the saved menu from its first message.</Typography>
      {path.slice(1).map((step, index) => (
        <Typography variant="body2" key={index} sx={{ overflowWrap: "anywhere" }}>
          {flow.nodes.find(item => item.id === path[index].nodeId)?.message || "Customer rule"} · {step.choice}
        </Typography>
      ))}
      {!node ? <Alert severity="warning">This step is missing. Check the linked step in Menu Builder.</Alert> : (
        <Paper variant="outlined" sx={{ p: 2 }}>
          <Stack spacing={1.5}>
            {node.type === "condition" ? (
              <Typography variant="body2">
                Choose a sample outcome for the {node.condition?.field.replaceAll("_", " ") ?? "customer"} rule
                {node.condition?.value ? " matching “" + node.condition.value + "”" : ""}.
              </Typography>
            ) : (
              <Typography dir="auto" sx={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{node.message}</Typography>
            )}
            {node.mediaUrl && /^https?:\/\//i.test(node.mediaUrl) && (
              node.mediaType === "image"
                ? <Box component="img" src={node.mediaUrl} alt="Menu attachment" referrerPolicy="no-referrer" sx={{ maxWidth: "100%", maxHeight: 240, objectFit: "contain" }} />
                : <Button href={node.mediaUrl} target="_blank" rel="noreferrer">Open menu attachment</Button>
            )}
            {list && node.type !== "condition" && !showList && (
              <Button variant="outlined" onClick={() => setShowList(true)}>{node.listButtonLabel || "View options"}</Button>
            )}
            {(!list || showList || node.type === "condition") && node.buttons.map((button, index) => {
              const label = node.type === "condition" ? (index === 0 ? "Matches" : "Does not match") : button.label;
              return <Button key={button.id} variant="outlined" disabled={path.length >= 50} onClick={() => follow(button, label)}>{label}</Button>;
            })}
            {!node.buttons.length && <Typography variant="caption" color="text.secondary">End of this branch</Typography>}
            {path.length >= 50 && <Alert severity="info">Step limit reached. Restart or go back to try another branch.</Alert>}
          </Stack>
        </Paper>
      )}
      <Stack direction="row" sx={{ gap: 1, flexWrap: "wrap" }}>
        <Button disabled={path.length < 2} onClick={() => { setPath(previous => previous.slice(0, -1)); setShowList(false); }}>Back one step</Button>
        <Button onClick={() => { setPath([start]); setShowList(false); }}>Restart preview</Button>
      </Stack>
      <Stack spacing={1.5}>
        <Typography variant="subtitle2">Saved menu tests</Typography>
        <Typography variant="body2" color="text.secondary">Save the choices you made and the message they led to. Run the path again after updating the menu.</Typography>
        {saved.error && <Alert severity="error">{saved.error}</Alert>}
        <TextField size="small" label="Test name" value={caseName} onChange={event => setCaseName(event.target.value.slice(0, 120))} />
        <Button disabled={saved.busy || !node || !caseName.trim()} sx={{ alignSelf: "flex-start" }} onClick={() => void savePath()}>Save menu test</Button>
        {saved.cases.map(example => (
          <Paper variant="outlined" sx={{ p: 1.5 }} key={example.id}>
            <Typography variant="subtitle2">{example.name}</Typography>
            <Stack direction="row" sx={{ flexWrap: "wrap" }}>
              <Button disabled={saved.busy} onClick={() => runPath(example)}>Run test</Button>
              <Button disabled={saved.busy} onClick={() => void saved.change("DELETE", example.id)}>Delete test</Button>
            </Stack>
            {outcomes[example.id] && (
              <Alert severity={outcomes[example.id].passed ? "success" : "warning"}>{outcomes[example.id].detail}</Alert>
            )}
          </Paper>
        ))}
      </Stack>
    </Stack>
  );
}
