import fs from 'node:fs';
import assert from 'node:assert/strict';
const origin='https://creativeconnects.web.id';
const xml=fs.readFileSync('public/sitemap.xml','utf8');
const urls=[...xml.matchAll(/<loc>(.*?)<\/loc>/g)].map(m=>m[1]);
assert.equal(new Set(urls).size,20);
assert(!urls.some(u=>/login|operations|dashboard|setup/.test(u)));
const robots=fs.readFileSync('public/robots.txt','utf8');
const rules=robots.split('\n').map(l=>l.match(/^(Allow|Disallow):\s*(.*)$/)).filter(Boolean);
function allowed(path){const matches=rules.filter(r=>new RegExp('^'+r[2].replace(/[.+?^{}()|[\]\\]/g,'\\$&').replaceAll('*','.*')).test(path)).sort((a,b)=>b[2].replaceAll('$','').length-a[2].replaceAll('$','').length);return matches[0]?.[1]==='Allow';}
for(const url of urls){
 const path=new URL(url).pathname;assert(allowed(path),`Crawler blocked: ${path}`);
 const html=fs.readFileSync(`build/client${path==='/'?'':path}/index.html`,'utf8');
 assert.match(html,/<title>[^<]+<\/title>/);assert.match(html,/name="description"/);
 const canonicals=[...html.matchAll(/<link[^>]*rel="canonical"[^>]*href="([^"]+)"[^>]*>/g)];
 assert.equal(canonicals.length,1,path);assert.equal(canonicals[0][1],url);
 assert.match(html,/<meta name="robots" content="index, follow/);
 assert.match(html,/<h[1-6][\s>]/,`No readable heading: ${path}`);
 const schemas=[...html.matchAll(/<script[^>]*type="application\/ld\+json"[^>]*>([\s\S]*?)<\/script>/g)];assert(schemas.length>0);
 for(const schema of schemas) assert(JSON.parse(schema[1])['@graph'].length>=3);
}
for(const path of ['/assets/example.js','/llms.txt','/llms-full.txt'])assert(allowed(path),path);
for(const path of ['/login','/setup','/api/v1/contacts','/operations','/inbox'])assert(!allowed(path),path);
for(const name of ['llms.txt','llms-full.txt']){const content=fs.readFileSync('public/'+name,'utf8');assert(content.includes('/industries/photography-studios'));assert(!content.includes('there is no public'));}
assert(fs.readFileSync('public/llms-full.txt','utf8').includes('Appointments'));
assert.match(fs.readFileSync('build/client/__spa-fallback.html','utf8'), /name="robots" content="noindex/);
const fallback=fs.readFileSync('build/client/__spa-fallback.html','utf8');
assert(fallback.includes('streamController.enqueue('), 'SPA hydration data was not serialized');
assert(fallback.includes('streamController.close()'), 'SPA hydration stream was not closed');
console.log(`Passed: ${urls.length} pre-rendered canonical pages, metadata, structured data, crawler access and LLM references.`);
