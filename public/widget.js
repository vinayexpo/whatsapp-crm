(function(){var e=`omnichat_widget_visitor_id`;function t(){let e=document.currentScript;if(e)return e;let t=document.getElementsByTagName(`script`);return t[t.length-1]}function n(){let t=window.localStorage.getItem(e);return t||(t=crypto.randomUUID(),window.localStorage.setItem(e,t)),t}async function r(e,t,n,r){let i=await fetch(`https://creativeconnects.web.id/api/widget${n}`,{...r,headers:{"Content-Type":`application/json`,"X-Widget-Key":e,"X-Visitor-Id":t,...r?.headers}});if(i.status===422){let e=await i.json().catch(()=>null);throw Error(e?.message??`Check your details and try again.`)}if(!i.ok)throw Error(`Chat is temporarily unavailable. Please try again.`);return i.json()}function i(){let e=document.createElement(`style`);e.textContent=`
    .omnichat-widget-launcher {
      position: fixed; bottom: 20px; right: 20px; width: 56px; height: 56px;
      border-radius: 50%; background: #5B6EF5; color: #fff; border: none;
      cursor: pointer; box-shadow: 0 4px 16px rgba(0,0,0,0.2); font-size: 24px;
      z-index: 999999; display: flex; align-items: center; justify-content: center;
    }
    .omnichat-widget-panel {
      position: fixed; bottom: 88px; right: 20px; width: 340px; max-width: calc(100vw - 40px);
      height: 480px; max-height: calc(100vh - 120px); background: #fff; border-radius: 12px;
      box-shadow: 0 8px 32px rgba(0,0,0,0.25); z-index: 999999; display: none;
      flex-direction: column; overflow: hidden; font-family: -apple-system, BlinkMacSystemFont, sans-serif;
    }
    .omnichat-widget-panel.open { display: flex; }
    .omnichat-widget-header {
      background: #5B6EF5; color: #fff; padding: 14px 16px; font-weight: 600; font-size: 15px;
    }
    .omnichat-widget-messages {
      flex: 1; overflow-y: auto; padding: 12px; display: flex; flex-direction: column; gap: 8px;
    }
    .omnichat-widget-bubble {
      max-width: 80%; padding: 8px 12px; border-radius: 12px; font-size: 13px; line-height: 1.4;
      white-space: pre-wrap; word-break: break-word;
    }
    .omnichat-widget-bubble.contact { align-self: flex-end; background: #5B6EF5; color: #fff; }
    .omnichat-widget-bubble.bot { align-self: flex-start; background: #f0f1f5; color: #1a1a1a; }
    .omnichat-widget-input-row {
      display: flex; gap: 8px; padding: 10px; border-top: 1px solid #eee;
    }
    .omnichat-widget-input {
      flex: 1; border: 1px solid #ddd; border-radius: 8px; padding: 8px 10px; font-size: 13px; outline: none;
    }
    .omnichat-widget-send {
      background: #5B6EF5; color: #fff; border: none; border-radius: 8px; padding: 0 14px; cursor: pointer; font-size: 13px;
    }
    .omnichat-widget-panel [hidden] { display: none !important; }
    .omnichat-widget-profile, .omnichat-widget-startup {
      padding: 16px; color: #1a1a1a; font-size: 14px; line-height: 1.5; overflow-y: auto;
    }
    .omnichat-widget-profile label { display: block; margin: 12px 0; font-weight: 600; }
    .omnichat-widget-profile input {
      display: block; box-sizing: border-box; width: 100%; margin-top: 4px;
      min-height: 42px; font-size: 16px; color: #1a1a1a; background: #fff;
    }
    .omnichat-widget-profile input:focus-visible { outline: 2px solid #5B6EF5; outline-offset: 2px; }
    .omnichat-widget-profile .omnichat-widget-send, .omnichat-widget-startup .omnichat-widget-send {
      min-height: 42px; margin-top: 8px; background: #4355cf;
    }
    .omnichat-widget-profile .omnichat-widget-send { width: 100%; }
    .omnichat-widget-profile .omnichat-widget-send:disabled { opacity: 0.65; cursor: default; }
    .omnichat-widget-profile-error { color: #a61b29; margin: 0; }
    .omnichat-widget-buttons {
      display: flex; flex-direction: column; gap: 6px; margin-top: 6px; align-self: flex-start; max-width: 80%;
    }
    .omnichat-widget-option {
      background: #fff; color: #5B6EF5; border: 1px solid #5B6EF5; border-radius: 8px;
      padding: 6px 10px; font-size: 13px; cursor: pointer; text-align: left;
    }
    .omnichat-widget-option:hover { background: #eef0ff; }
    .omnichat-widget-option:disabled { opacity: 0.5; cursor: default; }
  `,document.head.appendChild(e)}function a(e,t,n){let r=document.createElement(`div`);if(r.className=`omnichat-widget-bubble ${t.direction===`inbound`?`contact`:`bot`}`,r.textContent=t.text,r.dataset.messageId=t.id,e.appendChild(r),t.buttons&&t.buttons.length>0&&n){let r=document.createElement(`div`);r.className=`omnichat-widget-buttons`,t.buttons.forEach(e=>{let t=document.createElement(`button`);t.className=`omnichat-widget-option`,t.textContent=e.label,t.addEventListener(`click`,()=>{Array.from(r.querySelectorAll(`button`)).forEach(e=>e.disabled=!0),n(e)}),r.appendChild(t)}),e.appendChild(r)}return e.scrollTop=e.scrollHeight,r}function o(e){let t=e.dataset.widgetKey;if(!t){console.error(`Creative Connects widget: missing data-widget-key attribute`);return}i();let o=n(),s=new Set,c=[],l=null,u=document.createElement(`button`);u.className=`omnichat-widget-launcher`,u.setAttribute(`aria-label`,`Open chat`),u.textContent=`💬`;let d=document.createElement(`div`);d.className=`omnichat-widget-panel`;let f=document.createElement(`div`);f.className=`omnichat-widget-header`,f.textContent=`Chat with us`;let p=document.createElement(`div`);p.className=`omnichat-widget-startup`;let m=document.createElement(`div`);m.setAttribute(`role`,`status`);let h=document.createElement(`button`);h.type=`button`,h.className=`omnichat-widget-send`,h.textContent=`Try again`,p.append(m,h);let g=document.createElement(`form`);g.className=`omnichat-widget-profile`,g.hidden=!0,g.innerHTML=`
    <div>Enter your name and phone number to start the chat.</div>
    <label>Your name
      <input class="omnichat-widget-input" name="name" autocomplete="name" maxlength="120" required>
    </label>
    <label>Phone number with country code
      <input class="omnichat-widget-input" type="tel" name="phone" autocomplete="tel"
        placeholder="+91 98765 43210" maxlength="32" required>
    </label>
    <div class="omnichat-widget-profile-error" role="alert"></div>
    <button class="omnichat-widget-send" type="submit">Start chat</button>
  `;let _=g.querySelector(`input[name="name"]`),v=g.querySelector(`input[name="phone"]`),y=g.querySelector(`[role="alert"]`),b=g.querySelector(`button[type="submit"]`),x=document.createElement(`div`);x.className=`omnichat-widget-messages`,x.hidden=!0;let S=document.createElement(`div`);S.className=`omnichat-widget-input-row`,S.hidden=!0;let C=document.createElement(`input`);C.className=`omnichat-widget-input`,C.placeholder=`Type a message…`;let w=document.createElement(`button`);w.className=`omnichat-widget-send`,w.textContent=`Send`,S.appendChild(C),S.appendChild(w),d.append(f,p,g,x,S),document.body.appendChild(u),document.body.appendChild(d);let T=!1,E=!1;function D(e){s.has(e.id)||(e.direction===`inbound`&&c.length>0&&c.shift().element.remove(),s.add(e.id),l=e.id,a(x,e,e=>M(e.id,e.label,e.label)))}async function O(){if(l)try{let{data:e}=await r(t,o,`/messages?since=${encodeURIComponent(l)}`);e.forEach(D)}catch{}}function k(e){p.hidden=!0,g.hidden=!0,g.reset(),x.hidden=!1,S.hidden=!1,E=!0,e.messages.length===0&&e.welcomeMessage&&a(x,{id:`welcome`,direction:`outbound`,text:e.welcomeMessage,timestamp:new Date().toISOString()}),e.messages.forEach(D),setInterval(O,4e3),d.classList.contains(`open`)&&C.focus()}async function A(){if(!T){T=!0,m.textContent=`Opening chat…`,h.hidden=!0;try{let{data:e}=await r(t,o,`/bootstrap`);e.requiresProfile?(p.hidden=!0,g.hidden=!1,d.classList.contains(`open`)&&_.focus()):k(e)}catch{m.textContent=`We couldn’t open the chat. Please try again.`,h.hidden=!1,T=!1}}}h.addEventListener(`click`,A),g.addEventListener(`submit`,async e=>{if(e.preventDefault(),!(b.disabled||E)){b.disabled=!0,b.textContent=`Starting chat…`,y.textContent=``;try{let{data:e}=await r(t,o,`/profile`,{method:`POST`,body:JSON.stringify({name:_.value.trim(),phone:v.value.trim()})});k(e)}catch(e){y.textContent=e instanceof Error?e.message:`We couldn’t start the chat. Please try again.`}finally{b.disabled=!1,b.textContent=`Start chat`}}});let j=!1;async function M(e,n,i){if(!E||j||!e)return;j=!0,C.disabled=!0,w.disabled=!0;let s=a(x,{id:`pending-${Date.now()}`,direction:`inbound`,text:n??e,timestamp:new Date().toISOString()});c.push({text:n??e,element:s});try{let{data:n}=await r(t,o,`/messages`,{method:`POST`,body:JSON.stringify({text:e,buttonLabel:i})});D(n.message)}catch{}finally{j=!1,C.disabled=!1,w.disabled=!1,C.focus()}}async function N(){let e=C.value.trim();e&&(C.value=``,await M(e))}w.addEventListener(`click`,N),C.addEventListener(`keydown`,e=>{e.key===`Enter`&&(e.preventDefault(),N())}),u.addEventListener(`click`,()=>{let e=d.classList.toggle(`open`);u.setAttribute(`aria-expanded`,String(e)),u.setAttribute(`aria-label`,e?`Close chat`:`Open chat`),e&&A()})}var s=t();document.readyState===`loading`?document.addEventListener(`DOMContentLoaded`,()=>o(s),{once:!0}):o(s)})();