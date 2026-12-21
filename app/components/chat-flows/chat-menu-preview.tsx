import { useState } from "react";
import { Alert, Box, Button, Paper, Stack, Typography } from "@mui/material";
import type { ChatMenuFlow, ChatMenuFlowButton } from "~/data/types";

export function ChatMenuPreview({ flow }: { flow: ChatMenuFlow }) {
  const [path, setPath] = useState([{ nodeId: flow.entryNodeId, choice: "" }]);
  const [showList, setShowList] = useState(false);
  const current = path[path.length - 1];
  const node = flow.nodes.find(item => item.id === current.nodeId);
  const list = node && (node.renderAs === "list" || node.buttons.length > 3);
  const follow = (button: ChatMenuFlowButton, label: string) => {
    setPath(previous => [...previous, { nodeId: button.nextNodeId, choice: label }]);
    setShowList(false);
  };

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
        <Button onClick={() => { setPath([{ nodeId: flow.entryNodeId, choice: "" }]); setShowList(false); }}>Restart preview</Button>
      </Stack>
    </Stack>
  );
}
