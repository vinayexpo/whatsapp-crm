import { CompanyLanguageSettings } from "~/components/inbox/conversation-language";
import { Box, Paper, Stack, Tab, Tabs, Typography } from "@mui/material";
import { useSearchParams } from "react-router";
import { AppLayout } from "~/components/app-layout/app-layout";
import { RoleGuard } from "~/components/role-guard/role-guard";
import { useCrmStore } from "~/hooks/use-crm-store";
import { TasksPanel } from "~/components/productivity/tasks-panel";
import { SavedRepliesPanel } from "~/components/productivity/saved-replies-panel";
import { SegmentsPanel } from "~/components/productivity/segments-panel";
import { FeedbackPanel } from "~/components/productivity/feedback-panel";
import { AppointmentCarePanel } from "~/components/productivity/appointment-care-panel";
export function meta(){return [{title:'Team tools - Creative Connects'}];}
export default function TeamTools(){
 const {currentUser}=useCrmStore(),[params,setParams]=useSearchParams();const manager=currentUser?.role==='admin'||currentUser?.role==='manager';
 const tabs=[['tasks','Follow-up tasks'],...(manager?[['replies','Saved replies'],['segments','Customer segments'],['feedback','Satisfaction']]:[]),...(currentUser?.role==='admin'?[['appointments','Appointment care'],['languages','Languages']]:[])];const request=params.get('tab')??'tasks',tab=tabs.some(t=>t[0]===request)?request:'tasks';
 return <AppLayout><RoleGuard allow={['admin','manager','agent']}><Box sx={{p:{xs:2,md:4},flex:1,minWidth:0,overflowY:'auto'}}><Stack spacing={3} sx={{maxWidth:1200,mx:'auto'}}><Box><Typography variant="h4" sx={{fontSize:{xs:'1.5rem',md:'1.8rem'}}}>Team tools</Typography><Typography variant="body2" color="text.secondary" sx={{mt:0.5}}>Keep follow-ups, team answers and customer feedback in one place.</Typography></Box><Paper variant="outlined" sx={{minWidth:0}}><Tabs value={tab} onChange={(_,v)=>setParams({tab:v})} variant="scrollable" scrollButtons="auto" allowScrollButtonsMobile aria-label="Team tools sections">{tabs.map(([id,label])=><Tab key={id} value={id} label={label} id={`tools-tab-${id}`} aria-controls={`tools-panel-${id}`}/>)}</Tabs><Box role="tabpanel" id={`tools-panel-${tab}`} aria-labelledby={`tools-tab-${tab}`} sx={{p:{xs:2,md:3},minWidth:0,borderTop:1,borderColor:'divider'}}>{tab==='tasks'&&<TasksPanel/>}{tab==='replies'&&<SavedRepliesPanel/>}{tab==='segments'&&<SegmentsPanel/>}{tab==='feedback'&&<FeedbackPanel/>}{tab==='appointments'&&<AppointmentCarePanel/>}{tab==='languages'&&<CompanyLanguageSettings/>}</Box></Paper></Stack></Box></RoleGuard></AppLayout>;
}
