'use strict';
/* Phone formatting for Greek numbers only; never overwrite foreign numbers. */
(function(){
'use strict';
const country=document.getElementById('f_country_code');
const telephone=document.getElementById('f_telephone');
const mobile=document.getElementById('f_mobile');
if(!country||!telephone||!mobile)return;
function normalize(value){
 const original=value.trim();
 if(!original || country.value.trim().toUpperCase()!=='GR')return original;
 const compact=original.replace(/[\s()\-]+/g,'');
 if(/^\+[1-9]\d{0,2}\.\d{4,15}$/.test(compact))return compact;
 const match=compact.match(/^(?:\+30|0030)(\d{10})$/);
 const digits=match?match[1]:(/^\d{10}$/.test(compact)?compact:null);
 return digits&&/^(?:69\d{8}|2\d{9})$/.test(digits)?'+30.'+digits:original;
}
function format(input){input.value=normalize(input.value);}
function classify(){
 format(telephone);format(mobile);
 if(!mobile.value.trim() && /^\+30\.69\d{8}$/.test(telephone.value.trim())){
  mobile.value=telephone.value;telephone.value='';
 }
}
for(const input of [telephone,mobile]){
 input.addEventListener('blur',classify);
 input.addEventListener('change',classify);
}
country.addEventListener('change',classify);
classify();
})();
/* ELOT 743 / ISO 843 transliteration assistant. Suggestions require human verification. */
(function(){
'use strict';
const pairs=[['name','int_name'],['surname','int_surname'],['organization','int_organization'],['address','int_address'],['city','int_city'],['province','int_province']];
const single={Α:'A',Β:'V',Γ:'G',Δ:'D',Ε:'E',Ζ:'Z',Η:'I',Θ:'TH',Ι:'I',Κ:'K',Λ:'L',Μ:'M',Ν:'N',Ξ:'X',Ο:'O',Π:'P',Ρ:'R',Σ:'S',Τ:'T',Υ:'Y',Φ:'F',Χ:'CH',Ψ:'PS',Ω:'O'};
const combos={'ΑΙ':'AI','ΕΙ':'EI','ΟΙ':'OI','ΥΙ':'YI','ΟΥ':'OU','ΜΠ':'B','ΝΤ':'D','ΓΚ':'G','ΓΓ':'NG','ΤΣ':'TS','ΤΖ':'TZ'};
function greek(ch){return /[Α-Ω]/u.test(ch);}
function transliterate(value){
  const src=value.normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/ς/g,'σ');
  const chars=Array.from(src);let out='';
  for(let i=0;i<chars.length;i++){
    const ch=chars[i], upper=ch.toLocaleUpperCase('el-GR'), next=(chars[i+1]||'').toLocaleUpperCase('el-GR');
    const two=upper+next;
    let latin='',used=1;
    if((two==='ΑΥ'||two==='ΕΥ'||two==='ΗΥ')&&greek(upper)){
      const after=(chars[i+2]||'').toLocaleUpperCase('el-GR');
      const voiceless=/^[ΘΚΞΠΣΤΦΧΨ]$/u.test(after)||after==='';
      latin=(two==='ΑΥ'?'A':two==='ΕΥ'?'E':'I')+(voiceless?'F':'V');used=2;
    }else if(combos[two]){latin=combos[two];used=2;}
    else if(single[upper]){latin=single[upper];}
    else{out+=ch;continue;}
    const letters=chars.slice(i,i+used).filter(x=>/[Α-Ωα-ως]/u.test(x));
    const allUpper=letters.length>0&&letters.every(x=>x===x.toLocaleUpperCase('el-GR'));
    const initialUpper=ch===ch.toLocaleUpperCase('el-GR');
    out+=allUpper?latin:(initialUpper?latin.charAt(0)+latin.slice(1).toLowerCase():latin.toLowerCase());
    i+=used-1;
  }
  return out;
}
for(const [source,target] of pairs){
  const input=document.getElementById('f_'+source), output=document.getElementById('f_'+target);
  if(!input||!output)continue;
  let manual=output.value.trim()!=='';
  output.addEventListener('input',()=>{manual=true;output.dataset.manual='1';});
  input.addEventListener('input',()=>{if(!manual){output.value=transliterate(input.value);output.dataset.auto='1';}});
  if(!manual&&input.value.trim()!==''){output.value=transliterate(input.value);output.dataset.auto='1';}
}
})();
