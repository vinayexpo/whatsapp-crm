import { useLocation, useMatches } from "react-router";
import { industries } from "~/data/industries";
const origin="https://creativeconnects.web.id";
export function DiscoveryMeta(){
 const location=useLocation();
 const pathname=location.pathname.replace(/\/+$/, "") || "/";
 const industry=industries.find(i=>pathname===`/industries/${i.slug}`);
 const matches=useMatches();
 const publicPage=matches.length>1 && (["/","/industries","/privacy-policy","/terms"].includes(pathname)||Boolean(industry));
 if(!publicPage)return <meta name="robots" content="noindex, nofollow"/>;
 const url=origin+pathname+(pathname==="/"?"":"/");
 const title=industry?`AI and automation for ${industry.name} | Creative Connects`:pathname==="/industries"?"AI Automation by Industry | Creative Connects":pathname==="/privacy-policy"?"Privacy Policy | Creative Connects":pathname==="/terms"?"Terms | Creative Connects":"Creative Connects | WhatsApp AI Automation & Team Inbox";
 const description=industry?.description??(pathname==="/industries"?"Explore AI replies and business automation for education, healthcare, ecommerce, real estate and more.":pathname==="/privacy-policy"?"How Creative Connects handles personal and business communication data.":pathname==="/terms"?"Terms, responsibilities and third-party dependencies for using Creative Connects.":"AI-powered WhatsApp and Instagram communication with automation, a shared inbox, CRM, campaigns and commerce.");
 const schema={"@context":"https://schema.org","@graph":[
 {"@type":"Organization","@id":origin+"/#organization",name:"Creative Connects",url:origin+"/",logo:origin+"/icons/icon-512.png"},
 {"@type":"WebSite","@id":origin+"/#website",name:"Creative Connects",url:origin+"/",publisher:{"@id":origin+"/#organization"}},
 {"@type":"WebPage","@id":url+"#webpage",url,name:industry?`AI and automation for ${industry.name}`:pathname==="/industries"?"Industries - Creative Connects":pathname==="/privacy-policy"?"Privacy policy - Creative Connects":pathname==="/terms"?"Terms - Creative Connects":"Creative Connects - AI business communication",isPartOf:{"@id":origin+"/#website"}},
 ...(pathname==="/"?[{"@type":"SoftwareApplication",name:"Creative Connects",applicationCategory:"BusinessApplication",operatingSystem:"Web",url,description:"AI-powered WhatsApp and Instagram communication, team inbox, automation, campaigns, CRM and commerce.",publisher:{"@id":origin+"/#organization"}}]:[]),
 ...(industry?[{"@type":"BreadcrumbList",itemListElement:[{"@type":"ListItem",position:1,name:"Home",item:origin+"/"},{"@type":"ListItem",position:2,name:"Industries",item:origin+"/industries/"},{"@type":"ListItem",position:3,name:industry.name,item:url}]}]:[])
 ]};
 return <><meta name="robots" content="index, follow, max-image-preview:large"/><link rel="canonical" href={url}/><meta property="og:title" content={title}/><meta property="og:description" content={description}/><meta name="twitter:title" content={title}/><meta name="twitter:description" content={description}/><meta property="og:url" content={url}/><meta property="og:type" content="website"/><meta property="og:site_name" content="Creative Connects"/><meta property="og:image" content={origin+"/icons/icon-512.png"}/><meta property="og:image:alt" content="Creative Connects logo"/><meta name="twitter:card" content="summary"/><meta name="twitter:image" content={origin+"/icons/icon-512.png"}/><link rel="alternate" type="text/plain" href="/llms.txt" title="Creative Connects LLM reference"/><script type="application/ld+json" dangerouslySetInnerHTML={{__html:JSON.stringify(schema).replace(/</g,"\\u003c")}}/></>;
}
