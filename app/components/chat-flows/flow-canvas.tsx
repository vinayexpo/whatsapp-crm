import { useRef, useState } from "react";
import { Box, Button, Paper, Stack, Typography } from "@mui/material";
import AccountTreeRounded from "@mui/icons-material/AccountTreeRounded";
import DragIndicatorRounded from "@mui/icons-material/DragIndicatorRounded";
import type { ChatMenuFlowNode } from "~/data/types";

export function FlowCanvas({ nodes, entryId, onChange, onEdit }: { nodes: ChatMenuFlowNode[]; entryId: string; onChange: (nodes: ChatMenuFlowNode[]) => void; onEdit: (id: string) => void }) {
  const drag = useRef<{ id: string; x: number; y: number; left: number; top: number } | null>(null);
  const [connecting, setConnecting] = useState<{ nodeId: string; buttonId: string } | null>(null);
  const rowHeight = Math.max(240, ...nodes.map(n => 130 + n.buttons.length * 36));
  const positioned = nodes.map((n, i) => ({ ...n, position: n.position ?? { x: 32 + (i % 3) * 290, y: 32 + Math.floor(i / 3) * rowHeight } }));
  const width = Math.max(900, ...positioned.map((n) => n.position.x + 285));
  const height = Math.max(390, ...positioned.map((n) => n.position.y + rowHeight));
  function connect(id: string) {
    if (!connecting) return;
    onChange(nodes.map((n) => n.id === connecting.nodeId ? { ...n, buttons: n.buttons.map((b) => b.id === connecting.buttonId ? { ...b, nextNodeId: id } : b) } : n));
    setConnecting(null);
  }
  return <Stack spacing={1}>
    <Stack direction="row" useFlexGap sx={{ flexWrap: "wrap", gap: 1, alignItems: "center" }}><AccountTreeRounded color="primary" /><Typography variant="subtitle1" sx={{ fontWeight: 700 }}>Conversation canvas</Typography>{connecting && <Button onClick={() => setConnecting(null)}>Cancel connection</Button>}</Stack>
    <Typography variant="body2" color="text.secondary">Drag a step by its handle. Select a reply below a step, then choose its destination. Use the editors below for messages, conditions and keyboard-friendly connections.</Typography>
    <Box role="region" aria-label="Visual conversation flow" tabIndex={0} sx={{ overflow: "auto", maxHeight: 600, border: 1, borderColor: "divider", borderRadius: 2, bgcolor: "background.default" }}>
      <Box sx={{ position: "relative", width, height }}>
        <svg width={width} height={height} style={{ position: "absolute", inset: 0, pointerEvents: "none" }} aria-hidden="true">
          <defs><marker id="flow-arrow" markerWidth="8" markerHeight="8" refX="7" refY="4" orient="auto"><path d="M0,0 L8,4 L0,8" fill="#00785F" /></marker></defs>
          {positioned.flatMap((n) => n.buttons.map((b) => { const target = positioned.find((t) => t.id === b.nextNodeId); if (!target) return null; const x = n.position.x + 250; const y = n.position.y + 46; const tx = target.position.x; const ty = target.position.y + 40; return <path key={`${n.id}-${b.id}`} d={`M${x},${y} C${x + 65},${y} ${tx - 65},${ty} ${tx},${ty}`} fill="none" stroke="#00785F" strokeWidth="2" markerEnd="url(#flow-arrow)" />; }))}
        </svg>
        {positioned.map((node, index) => <Paper key={node.id} variant="outlined" sx={{ position: "absolute", left: node.position.x, top: node.position.y, width: 250, borderColor: entryId === node.id ? "primary.main" : "divider", p: 1.5 }}>
          <Stack direction="row" sx={{ alignItems: "center" }}>
            <Button aria-label={`Move step ${index + 1}`} size="small" sx={{ minWidth: 34, touchAction: "none", cursor: "grab" }}
              onPointerDown={(e) => { e.currentTarget.setPointerCapture(e.pointerId); drag.current = { id: node.id, x: e.clientX, y: e.clientY, left: node.position.x, top: node.position.y }; }}
              onPointerMove={(e) => { const d = drag.current; if (!d || d.id !== node.id) return; onChange(nodes.map((n) => n.id === node.id ? { ...n, position: { x: Math.max(0, d.left + e.clientX - d.x), y: Math.max(0, d.top + e.clientY - d.y) } } : n)); }}
              onPointerUp={() => { drag.current = null; }} onPointerCancel={() => { drag.current = null; }}
              onKeyDown={(e) => { const delta = { ArrowLeft: [-20, 0], ArrowRight: [20, 0], ArrowUp: [0, -20], ArrowDown: [0, 20] }[e.key]; if (!delta) return; e.preventDefault(); onChange(nodes.map((n) => n.id === node.id ? { ...n, position: { x: Math.max(0, node.position.x + delta[0]), y: Math.max(0, node.position.y + delta[1]) } } : n)); }}><DragIndicatorRounded fontSize="small" /></Button>
            <Button size="small" onClick={() => connecting ? connect(node.id) : onEdit(node.id)}>{connecting ? "Connect here" : `Step ${index + 1}${node.id === entryId ? " · Start" : ""}`}</Button>
          </Stack>
          <Typography variant="body2" sx={{ my: 1, overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{node.type === "condition" ? `If ${node.condition?.field ?? "…"} = ${node.condition?.value ?? "…"}` : node.message || "Write a message"}</Typography>
          <Stack spacing={0.25}>{node.buttons.map((b) => <Button key={b.id} size="small" variant={connecting?.buttonId === b.id ? "contained" : "text"} sx={{ justifyContent: "flex-start", textAlign: "left" }} onClick={() => setConnecting({ nodeId: node.id, buttonId: b.id })}>{b.label || "Untitled reply"} →</Button>)}</Stack>
        </Paper>)}
      </Box>
    </Box>
  </Stack>;
}
