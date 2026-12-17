import { useEffect, useState } from "react";
import { Alert, Box, Button, Checkbox, Chip, Divider, Paper, Stack, TextField, Typography } from "@mui/material";
import { Link } from "react-router";
import RefreshRounded from "@mui/icons-material/RefreshRounded";
import { apiRequest } from "~/utils/api-client";
import { Feedback, formatDate, Loading, SectionHeading, useRemote } from "./shared";
type Check={name:string;ok:boolean;detail:string};
type Connection={id:string;label:string;channel:string;status:string;lastWebhookAt:string|null;lastInboundAt:string|null;checkedAt:string|null;checks:Check[]};
export function HealthPanel(){
 const state=useRemote<Connection[]>("/api/v1/operations/health");
 if(!state.data)return <Loading error={state.error} retry={state.load}/>;
 return <Stack spacing={3}><SectionHeading title="Connection health">Check provider access and inbound activity for this company. Provider checks are read-only and send no messages.</SectionHeading><Feedback error={state.error} notice={state.notice}/>
 <Alert severity="info">No recent webhook does not necessarily mean a fault. Send a test message from your own phone to verify incoming delivery end to end.</Alert>
 {!state.data.length&&<Typography>No connections yet. Connect your business account in Settings.</Typography>}
 {state.data.map(c=><Paper key={c.id} variant="outlined" sx={{p:{xs:2,md:3}}}><Stack spacing={2}>
 <Stack direction={{xs:"column",sm:"row"}} sx={{justifyContent:"space-between",gap:1.5,alignItems:{sm:"center"}}}><Box><Typography variant="subtitle1" sx={{fontWeight:700}}>{c.label}</Typography><Typography variant="body2" color="text.secondary">{c.channel} · {c.status}</Typography></Box><Button variant="outlined" disabled={state.busy} onClick={()=>state.act(`/api/v1/operations/health/${c.id}/check`,undefined,"POST","Provider checks updated.")}>Run diagnostics</Button></Stack>
 <Typography variant="body2">Last processed webhook: {formatDate(c.lastWebhookAt)}<br/>Last incoming message: {formatDate(c.lastInboundAt)}<br/>Last check: {formatDate(c.checkedAt)}</Typography>
 {c.checks.map(check=><Alert key={check.name} severity={check.ok?"success":"warning"}><strong>{check.name}:</strong> {check.detail}</Alert>)}
 </Stack></Paper>)}<Button component={Link} to="/settings" sx={{alignSelf:"flex-start"}}>Manage API connections</Button></Stack>;
}
type Failure={id:string;campaign:string;contact:string;phone:string;reason:string;hint:string;retryable:boolean;category:string;recoveryCount:number};
type Failures={data:Failure[];page:number;lastPage:number;total:number};
export function RecoveryPanel(){
 const [rows,setRows]=useState<Failures|null>(null),[search,setSearch]=useState(""),[selected,setSelected]=useState<string[]>([]),[error,setError]=useState(""),[notice,setNotice]=useState(""),[busy,setBusy]=useState(false);
 async function load(page=1){setError("");try{setRows(await apiRequest<Failures>(`/api/v1/operations/failures?page=${page}&search=${encodeURIComponent(search)}`));setSelected([]);}catch(e){setError(e instanceof Error?e.message:"Could not load failures.");}}
 useEffect(()=>{void load();},[]);
 async function retry(){setBusy(true);setError("");try{const r=await apiRequest<{data:{queued:number}}>("/api/v1/operations/failures/retry",{method:"POST",body:JSON.stringify({recipients:selected})});setNotice(`${r.data.queued} recipients queued. Consent and campaign state will be checked again before sending.`);await load(rows?.page??1);}catch(e){setError(e instanceof Error?e.message:"Retry failed. Refresh the list and review the selections.");}finally{setBusy(false);}}
 return <Stack spacing={3}><SectionHeading title="Failed-message recovery">Review why campaign messages failed. Only known temporary rejections can be retried here, up to three times. Uncertain sends remain blocked to prevent duplicates.</SectionHeading><Feedback error={error} notice={notice}/><Stack component="form" onSubmit={e=>{e.preventDefault();void load();}} direction={{xs:"column",sm:"row"}} spacing={1.5}><TextField fullWidth size="small" label="Search campaign, recipient or error" value={search} onChange={e=>setSearch(e.target.value)}/><Button type="submit" variant="outlined" disabled={busy}>Search</Button><Button startIcon={<RefreshRounded/>} onClick={()=>load(rows?.page??1)} disabled={busy}>Refresh</Button></Stack>
 <Button variant="contained" disabled={!selected.length||busy} onClick={retry} sx={{alignSelf:"flex-start"}}>{busy?"Queueing...":`Retry selected (${selected.length})`}</Button>
 {!rows?<Loading error={error} retry={()=>load()}/>:<><Typography variant="body2" color="text.secondary">{rows.total} failed recipients</Typography>{!rows.data.length&&<Alert severity="info">No failed recipients match this search.</Alert>}{rows.data.map(r=><Paper key={r.id} variant="outlined" sx={{p:2}}><Stack spacing={1.5}><Stack direction="row" sx={{alignItems:"flex-start"}}><Checkbox disabled={!r.retryable||busy} checked={selected.includes(r.id)} slotProps={{input:{"aria-label":`Retry ${r.contact}`}}} onChange={e=>setSelected(s=>e.target.checked?[...s,r.id]:s.filter(id=>id!==r.id))}/><Box sx={{minWidth:0,flex:1}}><Typography sx={{fontWeight:700}}>{r.contact??"Deleted contact"} · {r.phone}</Typography><Typography variant="body2" color="text.secondary">{r.campaign}</Typography></Box><Chip size="small" label={r.retryable?"Retry available":"Review required"} color={r.retryable?"warning":"default"}/></Stack><Typography variant="body2" sx={{overflowWrap:"anywhere",whiteSpace:"pre-wrap"}}>{r.reason||"No provider detail was recorded."}</Typography><Divider/><Typography variant="body2" color="text.secondary">{r.hint}</Typography></Stack></Paper>)}<Stack direction="row" sx={{justifyContent:"space-between"}}><Button disabled={rows.page<=1||busy} onClick={()=>load(rows.page-1)}>Previous</Button><Typography variant="body2">Page {rows.page} of {rows.lastPage}</Typography><Button disabled={rows.page>=rows.lastPage||busy} onClick={()=>load(rows.page+1)}>Next</Button></Stack></>}
 </Stack>;
}
