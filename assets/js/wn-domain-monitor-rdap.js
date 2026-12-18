'use strict';

(()=>{
 const btn=document.getElementById('rdap-lookup'),status=document.getElementById('rdap-status'),form=btn.closest('form');
 const domain=form.elements.namedItem('domain_name'),registrar=form.elements.namedItem('registrar'),expiry=form.elements.namedItem('expires_on');
 const debug=document.getElementById('whois-debug'),debugRaw=document.getElementById('whois-debug-raw');

 btn.addEventListener('click',async()=>{
  const value=domain.value.trim();if(!value){status.textContent='Συμπλήρωσε πρώτα το domain.';return;}
  btn.disabled=true;status.textContent='Αναζήτηση…';
  if(debug){debug.style.display='none';debugRaw.textContent='';}
  try{
   const payload=new FormData();payload.set('action','rdap_lookup');payload.set('csrf',form.elements.namedItem('csrf').value);payload.set('domain_name',value);
   const res=await fetch(window.location.pathname,{method:'POST',body:payload,credentials:'same-origin',headers:{'Accept':'application/json'}});
   const data=await res.json();
   if(debug && typeof data.raw_response==='string'){
    debug.style.display='block';
    let parsed;
    try{parsed=JSON.parse(data.raw_response);}catch(_){parsed=null;}
    debugRaw.textContent=parsed?JSON.stringify(parsed,null,2):data.raw_response;
   }
   if(!res.ok||!data.ok){
    if(data.diagnostic){
     const d=data.diagnostic;
     const labels=Array.isArray(d.field_labels)?d.field_labels.join(', '):'—';
     status.textContent=(data.message||'Αποτυχία WHOIS')+' Διαγνωστικά: ζητήθηκε '+d.requested_domain+' · βρέθηκε '+d.returned_domain+' · μορφή '+d.whois_format+' · μήκος '+d.whois_length+' · πεδία: '+(labels||'κανένα')+' · Domain Name στο κείμενο: '+(d.contains_domain_name?'ναι':'όχι')+' · ζητούμενο domain στο κείμενο: '+(d.contains_requested_domain?'ναι':'όχι')+'.';
     return;
    }
    throw new Error(data.message||'Η αναζήτηση απέτυχε.');
   }
   // No popup for WHOIS responses that omit the domain identity.
   // Values remain visible for administrator review before saving.
   // Never silently replace a saved value; the administrator approves overwrites.
   if(data.registrar && (!registrar.value || confirm('Να αντικατασταθεί ο υπάρχων registrar με «'+data.registrar+'»;')))registrar.value=data.registrar;
   if(data.expires_on && (!expiry.value || confirm('Να αντικατασταθεί η υπάρχουσα ημερομηνία λήξης με '+data.expires_on+';')))expiry.value=data.expires_on;
   status.textContent=data.verified_domain===false?'Στοιχεία IPHOST χωρίς επιβεβαίωση domain: έλεγξέ τα πριν την αποθήκευση.':data.partial?'Η αναζήτηση ολοκληρώθηκε, αλλά λείπουν ορισμένα στοιχεία. Συμπλήρωσέ τα χειροκίνητα.':'Βρέθηκαν στοιχεία από '+(data.source||'WHOIS / RDAP')+'. Έλεγξέ τα και πάτησε Αποθήκευση.';
  }catch(e){status.textContent=e.message+' Μπορείς να καταχωρίσεις τα στοιχεία χειροκίνητα.';}
  finally{btn.disabled=false;}
 });
})();

