/* WebNexus IPHOST local-only international names. Curated geographic exonyms first; ELOT 743 fallback. */
(()=>{'use strict';
const map={Α:'A',Β:'V',Γ:'G',Δ:'D',Ε:'E',Ζ:'Z',Η:'I',Θ:'TH',Ι:'I',Κ:'K',Λ:'L',Μ:'M',Ν:'N',Ξ:'X',Ο:'O',Π:'P',Ρ:'R',Σ:'S',Τ:'T',Υ:'Y',Φ:'F',Χ:'CH',Ψ:'PS',Ω:'O'};
const geo={
 city:{'ΑΘΗΝΑ':'Athens','ΑΘΗΝΑΙ':'Athens','ΘΕΣΣΑΛΟΝΙΚΗ':'Thessaloniki','ΠΕΙΡΑΙΑΣ':'Piraeus','ΠΑΤΡΑ':'Patras','ΠΑΤΡΑΣ':'Patras','ΗΡΑΚΛΕΙΟ':'Heraklion','ΧΑΝΙΑ':'Chania','ΡΕΘΥΜΝΟ':'Rethymno','ΡΟΔΟΣ':'Rhodes','ΚΕΡΚΥΡΑ':'Corfu','ΛΑΡΙΣΑ':'Larissa','ΒΟΛΟΣ':'Volos','ΙΩΑΝΝΙΝΑ':'Ioannina','ΚΑΛΑΜΑΤΑ':'Kalamata','ΚΑΒΑΛΑ':'Kavala','ΧΑΛΚΙΔΑ':'Chalkida','ΚΟΡΙΝΘΟΣ':'Corinth','ΝΑΥΠΛΙΟ':'Nafplio','ΣΠΑΡΤΗ':'Sparta','ΛΑΜΙΑ':'Lamia','ΤΡΙΚΑΛΑ':'Trikala','ΚΟΖΑΝΗ':'Kozani','ΣΕΡΡΕΣ':'Serres','ΔΡΑΜΑ':'Drama','ΑΛΕΞΑΝΔΡΟΥΠΟΛΗ':'Alexandroupoli','ΚΟΜΟΤΗΝΗ':'Komotini','ΞΑΝΘΗ':'Xanthi','ΚΑΤΕΡΙΝΗ':'Katerini','ΠΡΕΒΕΖΑ':'Preveza','ΑΡΤΑ':'Arta','ΚΑΡΔΙΤΣΑ':'Karditsa','ΜΥΤΙΛΗΝΗ':'Mytilene','ΧΙΟΣ':'Chios','ΣΑΜΟΣ':'Samos','ΚΩΣ':'Kos','ΣΥΡΟΣ':'Syros','ΝΑΞΟΣ':'Naxos','ΠΑΡΟΣ':'Paros','ΣΑΝΤΟΡΙΝΗ':'Santorini','ΘΗΡΑ':'Thira','ΖΑΚΥΝΘΟΣ':'Zakynthos','ΚΕΦΑΛΟΝΙΑ':'Kefalonia','ΛΕΥΚΑΔΑ':'Lefkada','ΠΑΙΑΝΙΑ':'Paiania'},
 province:{'ΑΤΤΙΚΗ':'Attica','ΑΤΤΙΚΗΣ':'Attica','ΚΡΗΤΗ':'Crete','ΚΡΗΤΗΣ':'Crete','ΠΕΛΟΠΟΝΝΗΣΟΣ':'Peloponnese','ΠΕΛΟΠΟΝΝΗΣΟΥ':'Peloponnese','ΜΑΚΕΔΟΝΙΑ':'Macedonia','ΘΡΑΚΗ':'Thrace','ΗΠΕΙΡΟΣ':'Epirus','ΘΕΣΣΑΛΙΑ':'Thessaly','ΣΤΕΡΕΑ ΕΛΛΑΔΑ':'Central Greece','ΔΥΤΙΚΗ ΕΛΛΑΔΑ':'Western Greece','ΚΕΝΤΡΙΚΗ ΜΑΚΕΔΟΝΙΑ':'Central Macedonia','ΔΥΤΙΚΗ ΜΑΚΕΔΟΝΙΑ':'Western Macedonia','ΑΝΑΤΟΛΙΚΗ ΜΑΚΕΔΟΝΙΑ ΚΑΙ ΘΡΑΚΗ':'Eastern Macedonia and Thrace','ΝΟΤΙΟ ΑΙΓΑΙΟ':'South Aegean','ΒΟΡΕΙΟ ΑΙΓΑΙΟ':'North Aegean','ΙΟΝΙΑ ΝΗΣΙΑ':'Ionian Islands','ΑΘΗΝΩΝ':'Athens','ΠΕΙΡΑΙΩΣ':'Piraeus','ΘΕΣΣΑΛΟΝΙΚΗΣ':'Thessaloniki','ΑΧΑΙΑΣ':'Achaea','ΗΡΑΚΛΕΙΟΥ':'Heraklion','ΧΑΝΙΩΝ':'Chania','ΔΩΔΕΚΑΝΗΣΟΥ':'Dodecanese','ΚΟΡΙΝΘΙΑΣ':'Corinthia','ΜΕΣΣΗΝΙΑΣ':'Messenia','ΛΑΡΙΣΑΣ':'Larissa','ΕΥΒΟΙΑΣ':'Euboea'}
};
function normalized(v){return v.normalize('NFD').replace(/[\u0300-\u036f]/g,'').trim().replace(/\s+/g,' ').toUpperCase();}
const vowels=new Set(['Α','Ε','Η','Ι','Ο','Υ','Ω']);
function elot(value){const chars=Array.from(value.normalize('NFD').replace(/[\u0300-\u036f]/g,''));let out='';for(let i=0;i<chars.length;i++){const raw=chars[i],c=raw.toUpperCase(),next=(chars[i+1]||'').toUpperCase();let s,consume=false;
if((c==='Α'||c==='Ε'||c==='Η')&&next==='Υ'){const after=(chars[i+2]||'').toUpperCase();const voiced=!after||vowels.has(after)||'ΒΓΔΖΛΜΝΡ'.includes(after);s=(c==='Α'?'A':c==='Ε'?'E':'I')+(voiced?'V':'F');consume=true;}
else if(c==='Ο'&&next==='Υ'){s='OU';consume=true;}
else if(c==='Μ'&&next==='Π'){s='B';consume=true;}
else if(c==='Ν'&&next==='Τ'){s='NT';consume=true;}
else if(c==='Γ'&&next==='Κ'){s='G';consume=true;}
else if(c==='Γ'&&next==='Γ'){s='NG';consume=true;}
else if(c==='Τ'&&next==='Σ'){s='TS';consume=true;}
else if(c==='Τ'&&next==='Ζ'){s='TZ';consume=true;}
else if(c==='Α'&&next==='Ι'){s='AI';consume=true;}
else if(c==='Ε'&&next==='Ι'){s='EI';consume=true;}
else if(c==='Ο'&&next==='Ι'){s='OI';consume=true;}
else s=map[c]??raw;
out+=raw!==raw.toUpperCase()?s.toLowerCase():s;if(consume)i++;}return out;}
function convert(v,kind){const key=normalized(v);if(kind&&geo[kind]&&Object.prototype.hasOwnProperty.call(geo[kind],key))return geo[kind][key];return elot(v);}
const pairs=[['name','int_name'],['surname','int_surname'],['organization','int_organization'],['trade_name','int_trade_name'],['address','int_address'],['city','int_city','city'],['province','int_province','province']];
for(const [source,target,kind] of pairs){const a=document.querySelector(`[name="${source}"]`),b=document.querySelector(`[name="${target}"]`);if(!a||!b)continue;
let previous=convert(a.value,kind);
// Correct only the legacy ELOT-generated region spelling; preserve other manual values.
if(kind==='province'&&normalized(a.value)==='ΑΤΤΙΚΗ'&&normalized(b.value)==='ATTIKI')b.value='Attica';
let automatic=!b.value.trim()||b.value===previous;
if(!b.value.trim()&&a.value.trim())b.value=previous;
a.addEventListener('input',()=>{const current=convert(a.value,kind);if(automatic||b.value===previous){b.value=current;automatic=true;}previous=current;});
b.addEventListener('input',()=>{automatic=!b.value.trim()||b.value===convert(a.value,kind);});
}
})();
