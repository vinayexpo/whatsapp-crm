import { useCallback, useEffect, useState } from "react";
import { Alert, Button, Skeleton, Stack, Typography } from "@mui/material";
import { apiRequest } from "~/utils/api-client";
export function useRemote<T>(url: string) {
  const [data,setData]=useState<T|null>(null),[error,setError]=useState(""),[busy,setBusy]=useState(false),[notice,setNotice]=useState("");
  const load=useCallback(async()=>{ setError(""); try { const r=await apiRequest<{data:T}>(url);setData(r.data); }catch(e){setError(e instanceof Error?e.message:"Could not load this section. Retry below.");} },[url]);
  useEffect(()=>{setData(null);void load();},[load]);
  async function act(path:string,body?:unknown,method="POST",message="Saved.") {setBusy(true);setError("");setNotice("");try{const r=await apiRequest<{data:unknown}>(path,{method,body:body===undefined?undefined:JSON.stringify(body)});await load();setNotice(message);return r?.data??null;}catch(e){setError(e instanceof Error?e.message:"The action failed. Check your input and retry.");return undefined;}finally{setBusy(false);}}
  return {data,error,busy,notice,load,act};
}
export function Feedback({error,notice}:{error:string;notice:string}) {return <>{error&&<Alert severity="error">{error}</Alert>}{notice&&<Alert severity="success">{notice}</Alert>}</>;}
export function Loading({error,retry}:{error:string;retry:()=>void}) {return error?<Alert severity="error" action={<Button onClick={retry}>Retry</Button>}>{error}</Alert>:<Stack spacing={2} aria-label="Loading section"><Skeleton height={48}/><Skeleton height={120}/><Skeleton height={80}/></Stack>;}
export function SectionHeading({title,children}:{title:string;children:React.ReactNode}) {return <Stack spacing={0.75}><Typography variant="h6">{title}</Typography><Typography variant="body2" color="text.secondary" sx={{maxWidth:"72ch"}}>{children}</Typography></Stack>;}
export const formatDate=(date:string|null|undefined)=>date?new Date(date.endsWith("Z")||date.includes("+")?date:date.replace(" ","T")+"Z").toLocaleString():"Not recorded yet";
