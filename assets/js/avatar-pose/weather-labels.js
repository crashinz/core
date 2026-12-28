// Short postal/ISO labels; retain unknown regions instead of inventing abbreviations.
const usNames='Alabama:AL|Alaska:AK|Arizona:AZ|Arkansas:AR|California:CA|Colorado:CO|Connecticut:CT|Delaware:DE|District of Columbia:DC|Florida:FL|Georgia:GA|Hawaii:HI|Idaho:ID|Illinois:IL|Indiana:IN|Iowa:IA|Kansas:KS|Kentucky:KY|Louisiana:LA|Maine:ME|Maryland:MD|Massachusetts:MA|Michigan:MI|Minnesota:MN|Mississippi:MS|Missouri:MO|Montana:MT|Nebraska:NE|Nevada:NV|New Hampshire:NH|New Jersey:NJ|New Mexico:NM|New York:NY|North Carolina:NC|North Dakota:ND|Ohio:OH|Oklahoma:OK|Oregon:OR|Pennsylvania:PA|Rhode Island:RI|South Carolina:SC|South Dakota:SD|Tennessee:TN|Texas:TX|Utah:UT|Vermont:VT|Virginia:VA|Washington:WA|West Virginia:WV|Wisconsin:WI|Wyoming:WY';
const caNames='Alberta:AB|British Columbia:BC|Manitoba:MB|New Brunswick:NB|Newfoundland and Labrador:NL|Northwest Territories:NT|Nova Scotia:NS|Nunavut:NU|Ontario:ON|Prince Edward Island:PE|Quebec:QC|Saskatchewan:SK|Yukon:YT';
const mapping=s=>new Map(s.split('|').map(x=>x.split(':'))),us=mapping(usNames),ca=mapping(caNames),countries=new Map();
try{const names=new Intl.DisplayNames(['en'],{type:'region',fallback:'none'});for(let a=65;a<=90;a++)for(let b=65;b<=90;b++){const code=String.fromCharCode(a,b),name=names.of(code);if(name)countries.set(name,code==='US'?'USA':code);}}catch{}
countries.set('United States','USA');countries.set('United States of America','USA');countries.set('United Kingdom','UK');
export function compactCity(value){
 const parts=String(value||'').split(',').map(s=>s.trim()).filter(Boolean);
 if(parts.length<2)return parts.join(', ');
 const last=parts.length-1,country=parts[last],code=countries.get(country)||country;
 if(last>1){const regions=code==='USA'?us:code==='CA'?ca:null;parts[last-1]=regions?.get(parts[last-1])||parts[last-1];}
 parts[last]=code;return parts.join(', ');
}
