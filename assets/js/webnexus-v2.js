'use strict';
document.addEventListener('DOMContentLoaded',()=>{
  const body=document.body;
  document.querySelectorAll('[data-menu-open]').forEach(b=>b.addEventListener('click',()=>body.classList.add('menu-open')));
  document.querySelectorAll('[data-menu-close]').forEach(b=>b.addEventListener('click',()=>body.classList.remove('menu-open')));
  document.querySelectorAll('[data-password-toggle]').forEach(btn=>btn.addEventListener('click',()=>{const input=document.getElementById('password');if(!input)return;const show=input.type==='password';input.type=show?'text':'password';btn.textContent=show?'HIDE':'SHOW';btn.setAttribute('aria-label',show?'Hide password':'Show password');}));
  const closeDropdowns=(except=null)=>document.querySelectorAll('.dropdown.open').forEach(d=>{if(d!==except){d.classList.remove('open');const t=document.querySelector(`[data-dropdown="${d.id}"]`);if(t)t.setAttribute('aria-expanded','false');}});
  document.querySelectorAll('[data-dropdown]').forEach(btn=>btn.addEventListener('click',e=>{e.stopPropagation();const menu=document.getElementById(btn.dataset.dropdown);if(!menu)return;const open=!menu.classList.contains('open');closeDropdowns(menu);menu.classList.toggle('open',open);btn.setAttribute('aria-expanded',open?'true':'false');}));
  document.querySelectorAll('.dropdown').forEach(d=>d.addEventListener('click',e=>e.stopPropagation()));
  document.addEventListener('click',()=>closeDropdowns());
  document.addEventListener('keydown',e=>{if(e.key==='Escape'){closeDropdowns();body.classList.remove('menu-open');}});
});
(function(){var t=document.getElementById('r12-item-type'),d=document.getElementById('r12-domain-field'),p=document.getElementById('r12-package-field'),r=document.getElementById('r12-reference');if(!t)return;function sync(){var h=t.value==='hosting';if(d)d.style.display=h?'none':'';if(p)p.style.display=h?'':'none';if(r)r.required=!h;}t.addEventListener('change',sync);sync();})();

// R17: submit domain search in place, preserving viewport and results context.
document.addEventListener('DOMContentLoaded',()=>{
 const f=document.getElementById('wn-domain-search-form'),live=document.getElementById('wn-domain-search-live');if(f&&live){f.addEventListener('submit',async e=>{e.preventDefault();const b=f.querySelector('button[type="submit"]'),old=b?b.innerHTML:'';if(b){b.disabled=true;b.textContent='Checking…';}try{const r=await fetch(location.href,{method:'POST',body:new FormData(f),credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}});const html=await r.text(),doc=new DOMParser().parseFromString(html,'text/html'),next=doc.getElementById('wn-domain-search-live');if(next){live.innerHTML=next.innerHTML;live.scrollIntoView({behavior:'smooth',block:'nearest'});}else throw new Error('missing results');}catch(err){live.innerHTML='<div class="alert domain-alert">Search could not be completed. Please try again.</div>';}finally{if(b){b.disabled=false;b.innerHTML=old;}}});}
});


// R18.2: lightweight live mail counters and inbox refresh (30s, pauses in background tabs).
(()=>{
  const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
  const shell=document.getElementById('wn-mail-live');
  const isDashboard=!!document.querySelector('[data-ops-mail-total]');
  if(!shell&&!isDashboard)return;
  let busy=false;
  const applyCounts=d=>{
    document.querySelectorAll('[data-mail-count]').forEach(el=>{const k=el.dataset.mailCount;el.textContent=d.counts?.[k]??0;el.style.display=(d.counts?.[k]??0)>0?'':'none';});
    document.querySelectorAll('[data-ops-mail-count]').forEach(el=>{el.textContent=d.counts?.[el.dataset.opsMailCount]??0;});
    document.querySelectorAll('[data-mail-total],[data-ops-mail-total]').forEach(el=>el.textContent=d.total??0);
    const nc=document.querySelector('[data-live-notification-count]');if(nc&&d.notifications!==undefined)nc.textContent=d.notifications+' new';
    const nb=document.querySelector('[data-live-notification-button]');if(nb&&d.notifications!==undefined){let dot=nb.querySelector('.has-alert');if(d.notifications>0&&!dot){dot=document.createElement('i');dot.className='has-alert';nb.appendChild(dot);}if(d.notifications===0&&dot)dot.remove();}
  };
  const renderRows=d=>{
    if(!shell||!Array.isArray(d.rows))return;const box=shell.dataset.mailBox||'all',wrap=shell.querySelector('[data-mail-rows]');if(!wrap)return;
    const current=[...wrap.querySelectorAll('.mail-row')].map(x=>x.getAttribute('href')).join('|');
    const html=d.rows.map(m=>`<a class="mail-row ${m.unread?'unread':''}" href="/admin/mail-message.php?box=${encodeURIComponent(m.mailbox_key||box)}&uid=${Number(m.uid)||0}"><div class="mail-from"><strong>${esc(m.from)}</strong><small>${esc(m.from_email)}</small></div><div class="mail-subject"><small>${esc(m.mailbox_email)}</small>${esc(m.subject)}</div><time>${esc(m.date)}</time></a>`).join('');
    const next=d.rows.map(m=>`/admin/mail-message.php?box=${encodeURIComponent(m.mailbox_key||box)}&uid=${Number(m.uid)||0}`).join('|');
    if(current!==next)wrap.innerHTML=html||'<div class="notification-empty"><strong>No messages to show</strong><small>The inbox is empty.</small></div>';
    const latest=shell.querySelector('[data-mail-latest]');if(latest)latest.textContent=d.rows.length+' latest';
  };
  async function tick(){if(busy||document.hidden)return;busy=true;try{const box=shell?.dataset.mailBox||'all';const r=await fetch('/admin/mail-live.php?box='+encodeURIComponent(box),{credentials:'same-origin',cache:'no-store',headers:{'X-Requested-With':'XMLHttpRequest'}});if(!r.ok)return;const d=await r.json();if(d.ok){applyCounts(d);renderRows(d);}}catch(e){}finally{busy=false;}}
  tick();setInterval(tick,30000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)tick();});
})();


/* R20.3 Live Dashboard Metrics — no page refresh required */
(()=>{
 if(!document.querySelector('[data-live-stat]')) return;
 let busy=false;
 const set=(sel,val)=>{const el=document.querySelector(sel);if(el&&val!==undefined&&val!==null)el.textContent=val;};
 async function refreshDashboard(){
   if(busy||document.hidden)return; busy=true;
   try{
     const r=await fetch('/admin/dashboard-live.php',{credentials:'same-origin',cache:'no-store',headers:{'X-Requested-With':'XMLHttpRequest'}});
     if(!r.ok)return; const d=await r.json(); if(!d.ok)return;
     Object.entries(d.stats||{}).forEach(([k,v])=>set('[data-live-stat="'+k+'"]',v));
     const c=d.capacity;if(c){set('[data-hc="active"]',c.active);set('[data-hc="disk_used"]',Number(c.disk_used_gb).toFixed(2)+' GB');set('[data-hc="disk_allocated"]',Number(c.disk_allocated_gb).toFixed(2)+' GB');set('[data-hc="bandwidth"]',c.bandwidth_gb===null?'—':Number(c.bandwidth_gb).toFixed(2)+' GB');set('[data-hc="starter"]',c.starter);set('[data-hc="business"]',c.business);set('[data-hc="pro"]',c.pro);}
   }catch(e){}finally{busy=false;}
 }
 refreshDashboard();setInterval(refreshDashboard,15000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refreshDashboard();});
})();
