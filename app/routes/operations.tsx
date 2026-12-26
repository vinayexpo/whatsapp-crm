import { Box, Button, Paper, Stack, Tab, Tabs, Typography } from "@mui/material";
import { Link, useSearchParams } from "react-router";
import { AppLayout } from "~/components/app-layout/app-layout";
import { RoleGuard } from "~/components/role-guard/role-guard";
import { WorkspaceAgentsPanel } from "~/components/operations/workspace-agents";
import { HealthPanel, RecoveryPanel } from "~/components/operations/health-recovery";
import { WorkflowsPanel } from "~/components/operations/workflows";
import { AiPanel, SupportPanel } from "~/components/operations/support-ai";
import { BookingsPanel } from "~/components/operations/bookings";
const sections=[['health','Connections'],['recovery','Message recovery'],['workflows','Workflow testing'],['escalation','SLA escalation'],['ai','AI quality & budgets'],['reports','Agent reports'],['bookings','Appointments'],['agents','AI agents']] as const;
export function meta(){return [{title:"Operations · Creative Connects"},{name:"description",content:"Monitor connections, recover failed messages, test workflows and manage team operations."}];}
export default function Operations(){
 const [params,setParams]=useSearchParams(),requested=params.get("tab")??"health",tab=sections.some(([id])=>id===requested)?requested:"health";
 return <AppLayout><RoleGuard allow={["admin"]}><Box sx={{p:{xs:2,md:4},flex:1,minWidth:0,overflowY:"auto"}}><Stack spacing={3} sx={{maxWidth:1280,mx:"auto"}}><Stack direction={{xs:"column",sm:"row"}} sx={{justifyContent:"space-between",gap:1.5}}><Box><Typography variant="h4" sx={{fontSize:{xs:"1.5rem",md:"1.8rem"}}}>Operations</Typography><Typography variant="body2" color="text.secondary" sx={{mt:0.5}}>Keep connections, automations and customer service running smoothly.</Typography></Box><Button component={Link} to="/settings" sx={{alignSelf:"flex-start"}}>Workspace settings</Button></Stack><Paper variant="outlined" sx={{minWidth:0}}><Tabs value={tab} onChange={(_,value)=>setParams({tab:value})} variant="scrollable" scrollButtons="auto" allowScrollButtonsMobile aria-label="Operations sections" sx={{borderBottom:1,borderColor:"divider"}}>{sections.map(([id,label])=><Tab key={id} value={id} label={label} id={`operations-tab-${id}`} aria-controls={`operations-panel-${id}`}/>)}</Tabs><Box role="tabpanel" id={`operations-panel-${tab}`} aria-labelledby={`operations-tab-${tab}`} sx={{p:{xs:2,md:3},minWidth:0}}>{tab==="health"&&<HealthPanel/>}{tab==="recovery"&&<RecoveryPanel campaignId={params.get("campaign") ?? undefined}/>}{tab==="workflows"&&<WorkflowsPanel/>}{tab==="escalation"&&<SupportPanel/>}{tab==="ai"&&<AiPanel/>}{tab==="reports"&&<SupportPanel reports/>}{tab==="bookings"&&<BookingsPanel/>}{tab==="agents"&&<WorkspaceAgentsPanel/>}</Box></Paper></Stack></Box></RoleGuard></AppLayout>;
}
