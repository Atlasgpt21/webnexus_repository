(()=>{
 const map={'Α':'A','Β':'V','Γ':'G','Δ':'D','Ε':'E','Ζ':'Z','Η':'I','Θ':'TH','Ι':'I','Κ':'K','Λ':'L','Μ':'M','Ν':'N','Ξ':'X','Ο':'O','Π':'P','Ρ':'R','Σ':'S','Τ':'T','Υ':'Y','Φ':'F','Χ':'CH','Ψ':'PS','Ω':'O'};
 const pairs={'ΟΥ':'OU','ΑΙ':'AI','ΕΙ':'EI','ΟΙ':'OI','ΥΙ':'YI','ΜΠ':'B','ΝΤ':'D','ΓΚ':'G','ΓΓ':'NG','ΤΣ':'TS','ΤΖ':'TZ'};
 const unvoiced=new Set(['Θ','Κ','Ξ','Π','Σ','Τ','Φ','Χ','Ψ']);
 function elot(v){let x=(v||'').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toUpperCase();let out='';for(let i=0;i<x.length;i++){let two=x.slice(i,i+2);if(['ΑΥ','ΕΥ','ΗΥ'].includes(two)){out+=({'ΑΥ':'A','ΕΥ':'E','ΗΥ':'I'})[two]+(unvoiced.has(x[i+2])?'F':'V');i++;continue}if(pairs[two]){out+=pairs[two];i++;continue}out+=map[x[i]]||x[i]}return out}
 function refresh(form){const source=k=>form.querySelector('[data-elot-source="'+k+'"]')?.value||'';for(const k of ['first','last','org','trade','city','region']){let t=form.querySelector('[data-elot-target="'+k+'"]');if(t)t.value=elot(source(k))}let a=form.querySelector('[data-elot-target="address"]');if(a)a.value=elot([source('street'),source('number')].filter(Boolean).join(' '));let n=form.querySelector('#wn22-name');if(n)n.value=[source('first'),source('last')].filter(Boolean).join(' ')}
 document.querySelectorAll('#wn22-customer-form').forEach(form=>{form.addEventListener('input',e=>{if(e.target.matches('[data-elot-source]'))refresh(form)});form.addEventListener('submit',()=>refresh(form));refresh(form)})
})();
