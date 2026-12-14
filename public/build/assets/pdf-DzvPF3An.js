const M=["	",";",",","|"];function W(t){const r=String(t).replace(/^﻿/,"").split(/\r?\n/).filter(s=>s.trim()).slice(0,20);let n=",",a=-1;for(const s of M){const e=r.map(p=>I(p,s));if(!e.length||e[0]===0)continue;const x=e.filter(p=>p===e[0]).length*100+e[0];x>a&&(a=x,n=s)}return n}function I(t,r){let n=0,a=!1;for(const s of t)s==='"'?a=!a:s===r&&!a&&n++;return n}function _(t,r=null){const n=String(t??"").replace(/^﻿/,""),a=r??W(n),s=[];let e=[],o="",x=!1;for(let i=0;i<n.length;i++){const l=n[i];if(x){l==='"'?n[i+1]==='"'?(o+='"',i++):x=!1:o+=l;continue}l==='"'&&o===""?x=!0:l===a?(e.push(o),o=""):l===`
`||l==="\r"?(l==="\r"&&n[i+1]===`
`&&i++,e.push(o),s.push(e),e=[],o=""):o+=l}(o!==""||e.length)&&(e.push(o),s.push(e));const p=s.map(i=>i.map(l=>l.trim())).filter(i=>i.some(l=>l!=="")),E=Math.max(0,...p.map(i=>i.length));return{delimiter:a,rows:p.map(i=>[...i,...Array(E-i.length).fill("")])}}function N(t){return t?.length?t.filter(n=>n&&!/@/.test(n)&&!/^[+\d\s().-]{6,}$/.test(n)&&n.length<40).length>=Math.ceil(t.length*.7):!1}function B(t){const r=String(t??"");return/^[=+\-@\t\r]/.test(r)?`'${r}`:r}function k(t,r,n=","){const a=s=>{const e=B(s);return e.includes(n)||/["\r\n]/.test(e)?`"${e.replace(/"/g,'""')}"`:e};return[t,...r].map(s=>s.map(a).join(n)).join(`\r
`)+`\r
`}const P=842,j=595,b=36,y=8,A=13,O=/[MWmw@%]/,w=/[ilIjtf.,:;'|!\s]/,H=t=>O.test(t)?830:w.test(t)?280:/[A-Z0-9]/.test(t)?640:520,C=(t,r)=>[...t].reduce((n,a)=>n+H(a),0)*r/1e3;function T(t,r,n){if(t=String(t??"").replace(/\s+/g," ").trim(),C(t,n)<=r)return t;for(;t&&C(t+"…",n)>r;)t=t.slice(0,-1);return t+"…"}function L(t){const r={"…":133,"–":150,"—":151,"‘":145,"’":146,"“":147,"”":148,"•":149,"€":128};let n="";for(const a of t){const s=r[a]??a.codePointAt(0),e=s<=255?s:63,o=String.fromCharCode(e);n+=o==="("||o===")"||o==="\\"?"\\"+o:o}return n}function v({title:t,subtitle:r="",header:n,rows:a}){const s=P-b*2,e=a.slice(0,200),o=n.map((f,u)=>Math.min(220,Math.max(40,C(f,y)+8,...e.map(R=>Math.min(220,C(String(R[u]??""),y)+8))))),x=o.reduce((f,u)=>f+u,0),p=o.map(f=>f/x*s),E=Math.floor((j-b*2-48)/A),i=[];for(let f=0;f<Math.max(1,a.length);f+=E)i.push(a.slice(f,f+E));const l=i.map((f,u)=>{const R=[],S=($,m,d,F=y,h=!1)=>R.push(`BT /${h?"F2":"F1"} ${F} Tf ${$.toFixed(1)} ${m.toFixed(1)} Td (${L(d)}) Tj ET`);let g=j-b;S(b,g-12,T(t,s,13),13,!0),S(b,g-26,T(`${r}  ·  Página ${u+1} de ${i.length}`,s,8),8),g-=44,R.push(`0.93 0.95 0.97 rg ${b} ${(g-4).toFixed(1)} ${s} ${A} re f 0 0 0 rg`);let c=b;return n.forEach(($,m)=>{S(c+3,g,T($,p[m]-6,y),y,!0),c+=p[m]}),g-=A,f.forEach(($,m)=>{m%2===1&&R.push(`0.97 0.98 0.99 rg ${b} ${(g-4).toFixed(1)} ${s} ${A} re f 0 0 0 rg`);let d=b;n.forEach((F,h)=>{S(d+3,g,T($[h],p[h]-6,y)),d+=p[h]}),g-=A}),R.join(`
`)});return G(l,P,j)}function G(t,r,n,{images:a=[],links:s=[]}={}){const e=[],o=c=>e.push(c)&&e.length,x=o("<< /Type /Catalog /Pages 2 0 R >>");o("PAGES_PLACEHOLDER");const p=o("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>"),E=o("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>"),i=a.map(c=>{let $="";for(let d=0;d<c.data.length;d++)$+=String.fromCharCode(c.data[d]);const m=o(`<< /Type /XObject /Subtype /Image /Width ${c.width} /Height ${c.height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${c.data.length} >>
stream
${$}
endstream`);return`/${c.name} ${m} 0 R`}),l=i.length?` /XObject << ${i.join(" ")} >>`:"",f=[];t.forEach((c,$)=>{const m=o(`<< /Length ${c.length} >>
stream
${c}
endstream`),d=(s[$]??[]).map(h=>o(`<< /Type /Annot /Subtype /Link /Rect [${[h.x,h.y,h.x+h.w,h.y+h.h].map(D=>D.toFixed(1)).join(" ")}] /Border [0 0 0] /A << /S /URI /URI (${U(h.uri)}) >> >>`)),F=d.length?` /Annots [${d.map(h=>`${h} 0 R`).join(" ")}]`:"";f.push(o(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${r} ${n}] /Resources << /Font << /F1 ${p} 0 R /F2 ${E} 0 R >>${l} >> /Contents ${m} 0 R${F} >>`))}),e[1]=`<< /Type /Pages /Kids [${f.map(c=>`${c} 0 R`).join(" ")}] /Count ${f.length} >>`;let u=`%PDF-1.4
%âãÏÓ
`;const R=[];e.forEach((c,$)=>{R.push(u.length),u+=`${$+1} 0 obj
${c}
endobj
`});const S=u.length;u+=`xref
0 ${e.length+1}
0000000000 65535 f 
`;for(const c of R)u+=`${String(c).padStart(10,"0")} 00000 n 
`;u+=`trailer
<< /Size ${e.length+1} /Root ${x} 0 R >>
startxref
${S}
%%EOF
`;const g=new Uint8Array(u.length);for(let c=0;c<u.length;c++)g[c]=u.charCodeAt(c)&255;return g}function U(t){return String(t??"").replace(/[^\x21-\x7e]/g,n=>encodeURIComponent(n)).replace(/([\\()])/g,"\\$1")}export{C as a,v as b,G as c,T as f,N as l,_ as p,k as t,L as w};
