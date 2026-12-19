import { useEffect, useState } from "react";
import { Alert, Box, Button, Checkbox, Divider, FormControlLabel, MenuItem, Paper, Stack, TextField, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";
import { Feedback, formatDate, Loading, SectionHeading, useRemote } from "./shared";
type Definition={name:string;description?:string;trigger:unknown;conditions:unknown[];actions:unknown[]};
type History={definition:Definition;revisions:{id:number;definition:Definition;createdAt:string}[];runs:{id:number;status:string;steps:{type?:string;status:string;detail?:string}[];createdAt:string}[]};
type Preview={matched:boolean;triggerMatched:boolean;conditions:{field:string;matched:boolean}[];steps:{type:string;value:unknown;wouldRun:boolean}[];note:string;conflicts?:{overlap:boolean;priority:string;candidates:{kind:string;name:string;detail:string}[]}};
export function WorkflowsPanel(){
 const state=useRemote<{flows:{uuid:string;name:string;status:string;kind:"automation"|"menu"}[];conversations:{id:string;name:string}[]}>("/api/v1/operations/workflows");
 const [flow,setFlow]=useState(""),[conversation,setConversation]=useState(""),[message,setMessage]=useState(""),[newContact,setNewContact]=useState(false),[history,setHistory]=useState<History|null>(null),[preview,setPreview]=useState<Preview|null>(null),[error,setError]=useState(""),[busy,setBusy]=useState(false),[notice,setNotice]=useState("");
 const [conflicts,setConflicts]=useState<Preview["conflicts"]>();
 const flowPath=state.data?.flows.find(f=>`${f.kind}:${f.uuid}`===flow)?.kind==="menu"?"menus":"workflows";
 const flowId=flow.split(":")[1]??"";
 async function loadHistory(){if(!flow)return;try{const r=await apiRequest<{data:History}>(`/api/v1/operations/${flowPath}/${flowId}`);setHistory(r.data);}catch(e){setError(e instanceof Error?e.message:"Could not load history.");}}
 useEffect(()=>{setHistory(null);setPreview(null);void loadHistory();},[flow]);
 async function simulate(){setBusy(true);setError("");try{const r=await apiRequest<{data:Preview}>(`/api/v1/operations/${flowPath}/${flowId}/preview`,{method:"POST",body:JSON.stringify({conversationId:conversation,message,newContact})});setPreview(r.data);setConflicts(r.data.conflicts);}catch(e){setError(e instanceof Error?e.message:"Preview failed.");}finally{setBusy(false);}}
 async function checkConflicts(){
  setBusy(true);setError("");setConflicts(undefined);
  try {
   const response=await apiRequest<{data:Preview["conflicts"]}>("/api/v1/operations/workflows/conflicts",{method:"POST",body:JSON.stringify({conversationId:conversation,message,newContact})});
   setConflicts(response.data);
  } catch (failure) {setError(failure instanceof Error ? failure.message : "Conflict check failed.");}
  finally {setBusy(false);}
 }
 async function restore(id:number){setBusy(true);setError("");try{await apiRequest(`/api/v1/operations/${flowPath}/${flowId}/restore/${id}`,{method:"POST"});setNotice("Revision restored with execution disabled. Preview it before activation.");await loadHistory();}catch(e){setError(e instanceof Error?e.message:"Restore failed.");}finally{setBusy(false);}}
 if(!state.data)return <Loading error={state.error} retry={state.load}/>;
 return <Stack spacing={3}><SectionHeading title="Workflow testing & history">Test automation triggers and conditions with a real contact and sample message. Preview never sends a message or changes the contact.</SectionHeading><Feedback error={error} notice={notice}/><TextField select fullWidth label="Workflow" value={flow} onChange={e=>setFlow(e.target.value)}>{state.data.flows.map(f=><MenuItem key={f.uuid} value={`${f.kind}:${f.uuid}`}>{f.kind==="menu"?"Menu: ":"Automation: "}{f.name} · {f.status}</MenuItem>)}</TextField>{!state.data.flows.length&&<Alert severity="info">Create an automation first. New edits will have an immutable revision history.</Alert>}
 <Stack direction={{xs:"column",sm:"row"}} spacing={2}><TextField select fullWidth label="Contact context" value={conversation} onChange={e=>setConversation(e.target.value)}>{state.data.conversations.map(c=><MenuItem key={c.id} value={c.id}>{c.name}</MenuItem>)}</TextField><TextField fullWidth label="Sample incoming message" value={message} onChange={e=>setMessage(e.target.value)}/></Stack><FormControlLabel control={<Checkbox checked={newContact} onChange={e=>setNewContact(e.target.checked)}/>} label="Simulate a new contact"/><Stack direction="row" sx={{gap:1,flexWrap:"wrap"}}>
 <Button variant="contained" disabled={busy||!conversation||!message.trim()} onClick={checkConflicts}>Check reply conflicts</Button>
 <Button variant="outlined" disabled={busy||!flow||!conversation||!message.trim()} onClick={simulate}>Run preview</Button>
 </Stack>
 {preview&&<Paper variant="outlined" sx={{p:2}}><Stack spacing={1.5}><Alert severity={preview.matched?"success":"info"}>{preview.matched?"Conditions matched. The actions below would be considered.":"This sample does not match the trigger and conditions."}</Alert>{preview.conditions.map((c,i)=><Typography key={i} variant="body2">{c.field}: {c.matched?"matched":"did not match"}</Typography>)}{preview.steps.map((s,i)=><Box key={i}><Typography sx={{fontWeight:600}}>{s.type} · {s.wouldRun?"would run":"skipped"}</Typography><Typography variant="body2" sx={{overflowWrap:"anywhere"}}>{typeof s.value==="string"?s.value:JSON.stringify(s.value)}</Typography></Box>)}<Typography variant="body2" color="text.secondary">{preview.note}</Typography></Stack></Paper>}
 {conflicts && <Paper variant="outlined" sx={{p:2}}><Stack spacing={1}>
   <Typography variant="h6">Reply conflicts</Typography>
   <Alert severity={conflicts.overlap ? "warning" : "info"}>
     {conflicts.overlap ? "Multiple rules can respond to this sample." : "No overlapping reply rules matched this sample."}
   </Alert>
   {conflicts.candidates.map((candidate, index) => <Typography key={index} variant="body2">
     {candidate.kind} ? {candidate.name}. {candidate.detail}
   </Typography>)}
   <Typography variant="body2" color="text.secondary">{conflicts.priority}</Typography>
 </Stack></Paper>}
 {flow&&<><Divider/><Typography variant="h6">Saved revisions</Typography><Typography variant="body2" color="text.secondary">Restoring pauses execution by making the automation a draft. Existing queued work is checked against current flow state.</Typography>{history?.revisions.map(v=><Paper variant="outlined" key={v.id} sx={{p:2}}><Stack spacing={1.5}><Stack direction={{xs:"column",sm:"row"}} sx={{justifyContent:"space-between",gap:1}}><Box><Typography sx={{fontWeight:600}}>Revision {v.id} · {v.definition.name}</Typography><Typography variant="body2" color="text.secondary">{formatDate(v.createdAt)}</Typography></Box><Button variant="outlined" disabled={busy} onClick={()=>restore(v.id)}>Restore & pause</Button></Stack><Box component="details"><Box component="summary" sx={{cursor:"pointer"}}>View definition</Box><Box component="pre" sx={{whiteSpace:"pre-wrap",overflowWrap:"anywhere",typography:"caption"}}>{JSON.stringify(v.definition,null,2)}</Box></Box></Stack></Paper>)}{history&&!history.revisions.length&&<Typography variant="body2">No saved revisions yet. The current definition is retained when you next edit this flow.</Typography>}
 <Typography variant="h6">Recent executions</Typography><Typography variant="body2" color="text.secondary">Action processing and queued AI generation are separate from provider delivery. Check the inbox for sent, delivered or failed results.</Typography>{history?.runs.map(r=><Paper key={r.id} variant="outlined" sx={{p:2}}><Typography sx={{fontWeight:600}}>{r.status} · {formatDate(r.createdAt)}</Typography>{r.steps.map((s,i)=><Typography key={i} variant="body2">{s.type} {s.status}{s.detail?` · ${s.detail}`:""}</Typography>)}</Paper>)}{history&&!history.runs.length&&<Typography variant="body2">No executions recorded since this update.</Typography>}</>}
 </Stack>;
}
