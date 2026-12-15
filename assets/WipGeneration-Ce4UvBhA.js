import{a as at,d as st,r as q,j as c,Z as Se,I as ht,bl as mt,aB as Be,g as pt,M as lt,B as je,bm as yt,bn as bt,z as Ie,bo as X,bp as wt,bq as xt,P as Ct,p as Nt,x as Et,br as _t}from"./index-DkHfVgdf.js";import{g as Pt}from"./reactVendor--Eh9ivFN.js";import{Q as ct}from"./index-B0X-2v9_.js";import{E as Bt}from"./eye-CKOAGIrd.js";import"./chartVendor-PvBfBjQs.js";import"./mapVendor-B_c_UjRQ.js";var Q={},re,Re;function vt(){return Re||(Re=1,re=function(){return typeof Promise=="function"&&Promise.prototype&&Promise.prototype.then}),re}var ie={},U={},qe;function V(){if(qe)return U;qe=1;let r;const i=[0,26,44,70,100,134,172,196,242,292,346,404,466,532,581,655,733,815,901,991,1085,1156,1258,1364,1474,1588,1706,1828,1921,2051,2185,2323,2465,2611,2761,2876,3034,3196,3362,3532,3706];return U.getSymbolSize=function(n){if(!n)throw new Error('"version" cannot be null or undefined');if(n<1||n>40)throw new Error('"version" should be in range from 1 to 40');return n*4+17},U.getSymbolTotalCodewords=function(n){return i[n]},U.getBCHDigit=function(a){let n=0;for(;a!==0;)n++,a>>>=1;return n},U.setToSJISFunction=function(n){if(typeof n!="function")throw new Error('"toSJISFunc" is not a valid function.');r=n},U.isKanjiModeEnabled=function(){return typeof r<"u"},U.toSJIS=function(n){return r(n)},U}var oe={},Ae;function ve(){return Ae||(Ae=1,(function(r){r.L={bit:1},r.M={bit:0},r.Q={bit:3},r.H={bit:2};function i(a){if(typeof a!="string")throw new Error("Param is not a string");switch(a.toLowerCase()){case"l":case"low":return r.L;case"m":case"medium":return r.M;case"q":case"quartile":return r.Q;case"h":case"high":return r.H;default:throw new Error("Unknown EC Level: "+a)}}r.isValid=function(n){return n&&typeof n.bit<"u"&&n.bit>=0&&n.bit<4},r.from=function(n,e){if(r.isValid(n))return n;try{return i(n)}catch{return e}}})(oe)),oe}var ae,ke;function St(){if(ke)return ae;ke=1;function r(){this.buffer=[],this.length=0}return r.prototype={get:function(i){const a=Math.floor(i/8);return(this.buffer[a]>>>7-i%8&1)===1},put:function(i,a){for(let n=0;n<a;n++)this.putBit((i>>>a-n-1&1)===1)},getLengthInBits:function(){return this.length},putBit:function(i){const a=Math.floor(this.length/8);this.buffer.length<=a&&this.buffer.push(0),i&&(this.buffer[a]|=128>>>this.length%8),this.length++}},ae=r,ae}var se,Te;function jt(){if(Te)return se;Te=1;function r(i){if(!i||i<1)throw new Error("BitMatrix size must be defined and greater than 0");this.size=i,this.data=new Uint8Array(i*i),this.reservedBit=new Uint8Array(i*i)}return r.prototype.set=function(i,a,n,e){const t=i*this.size+a;this.data[t]=n,e&&(this.reservedBit[t]=!0)},r.prototype.get=function(i,a){return this.data[i*this.size+a]},r.prototype.xor=function(i,a,n){this.data[i*this.size+a]^=n},r.prototype.isReserved=function(i,a){return this.reservedBit[i*this.size+a]},se=r,se}var le={},Me;function It(){return Me||(Me=1,(function(r){const i=V().getSymbolSize;r.getRowColCoords=function(n){if(n===1)return[];const e=Math.floor(n/7)+2,t=i(n),o=t===145?26:Math.ceil((t-13)/(2*e-2))*2,s=[t-7];for(let l=1;l<e-1;l++)s[l]=s[l-1]-o;return s.push(6),s.reverse()},r.getPositions=function(n){const e=[],t=r.getRowColCoords(n),o=t.length;for(let s=0;s<o;s++)for(let l=0;l<o;l++)s===0&&l===0||s===0&&l===o-1||s===o-1&&l===0||e.push([t[s],t[l]]);return e}})(le)),le}var ce={},De;function Rt(){if(De)return ce;De=1;const r=V().getSymbolSize,i=7;return ce.getPositions=function(n){const e=r(n);return[[0,0],[e-i,0],[0,e-i]]},ce}var de={},Le;function qt(){return Le||(Le=1,(function(r){r.Patterns={PATTERN000:0,PATTERN001:1,PATTERN010:2,PATTERN011:3,PATTERN100:4,PATTERN101:5,PATTERN110:6,PATTERN111:7};const i={N1:3,N2:3,N3:40,N4:10};r.isValid=function(e){return e!=null&&e!==""&&!isNaN(e)&&e>=0&&e<=7},r.from=function(e){return r.isValid(e)?parseInt(e,10):void 0},r.getPenaltyN1=function(e){const t=e.size;let o=0,s=0,l=0,u=null,m=null;for(let f=0;f<t;f++){s=l=0,u=m=null;for(let b=0;b<t;b++){let g=e.get(f,b);g===u?s++:(s>=5&&(o+=i.N1+(s-5)),u=g,s=1),g=e.get(b,f),g===m?l++:(l>=5&&(o+=i.N1+(l-5)),m=g,l=1)}s>=5&&(o+=i.N1+(s-5)),l>=5&&(o+=i.N1+(l-5))}return o},r.getPenaltyN2=function(e){const t=e.size;let o=0;for(let s=0;s<t-1;s++)for(let l=0;l<t-1;l++){const u=e.get(s,l)+e.get(s,l+1)+e.get(s+1,l)+e.get(s+1,l+1);(u===4||u===0)&&o++}return o*i.N2},r.getPenaltyN3=function(e){const t=e.size;let o=0,s=0,l=0;for(let u=0;u<t;u++){s=l=0;for(let m=0;m<t;m++)s=s<<1&2047|e.get(u,m),m>=10&&(s===1488||s===93)&&o++,l=l<<1&2047|e.get(m,u),m>=10&&(l===1488||l===93)&&o++}return o*i.N3},r.getPenaltyN4=function(e){let t=0;const o=e.data.length;for(let l=0;l<o;l++)t+=e.data[l];return Math.abs(Math.ceil(t*100/o/5)-10)*i.N4};function a(n,e,t){switch(n){case r.Patterns.PATTERN000:return(e+t)%2===0;case r.Patterns.PATTERN001:return e%2===0;case r.Patterns.PATTERN010:return t%3===0;case r.Patterns.PATTERN011:return(e+t)%3===0;case r.Patterns.PATTERN100:return(Math.floor(e/2)+Math.floor(t/3))%2===0;case r.Patterns.PATTERN101:return e*t%2+e*t%3===0;case r.Patterns.PATTERN110:return(e*t%2+e*t%3)%2===0;case r.Patterns.PATTERN111:return(e*t%3+(e+t)%2)%2===0;default:throw new Error("bad maskPattern:"+n)}}r.applyMask=function(e,t){const o=t.size;for(let s=0;s<o;s++)for(let l=0;l<o;l++)t.isReserved(l,s)||t.xor(l,s,a(e,l,s))},r.getBestMask=function(e,t){const o=Object.keys(r.Patterns).length;let s=0,l=1/0;for(let u=0;u<o;u++){t(u),r.applyMask(u,e);const m=r.getPenaltyN1(e)+r.getPenaltyN2(e)+r.getPenaltyN3(e)+r.getPenaltyN4(e);r.applyMask(u,e),m<l&&(l=m,s=u)}return s}})(de)),de}var $={},Fe;function dt(){if(Fe)return $;Fe=1;const r=ve(),i=[1,1,1,1,1,1,1,1,1,1,2,2,1,2,2,4,1,2,4,4,2,4,4,4,2,4,6,5,2,4,6,6,2,5,8,8,4,5,8,8,4,5,8,11,4,8,10,11,4,9,12,16,4,9,16,16,6,10,12,18,6,10,17,16,6,11,16,19,6,13,18,21,7,14,21,25,8,16,20,25,8,17,23,25,9,17,23,34,9,18,25,30,10,20,27,32,12,21,29,35,12,23,34,37,12,25,34,40,13,26,35,42,14,28,38,45,15,29,40,48,16,31,43,51,17,33,45,54,18,35,48,57,19,37,51,60,19,38,53,63,20,40,56,66,21,43,59,70,22,45,62,74,24,47,65,77,25,49,68,81],a=[7,10,13,17,10,16,22,28,15,26,36,44,20,36,52,64,26,48,72,88,36,64,96,112,40,72,108,130,48,88,132,156,60,110,160,192,72,130,192,224,80,150,224,264,96,176,260,308,104,198,288,352,120,216,320,384,132,240,360,432,144,280,408,480,168,308,448,532,180,338,504,588,196,364,546,650,224,416,600,700,224,442,644,750,252,476,690,816,270,504,750,900,300,560,810,960,312,588,870,1050,336,644,952,1110,360,700,1020,1200,390,728,1050,1260,420,784,1140,1350,450,812,1200,1440,480,868,1290,1530,510,924,1350,1620,540,980,1440,1710,570,1036,1530,1800,570,1064,1590,1890,600,1120,1680,1980,630,1204,1770,2100,660,1260,1860,2220,720,1316,1950,2310,750,1372,2040,2430];return $.getBlocksCount=function(e,t){switch(t){case r.L:return i[(e-1)*4+0];case r.M:return i[(e-1)*4+1];case r.Q:return i[(e-1)*4+2];case r.H:return i[(e-1)*4+3];default:return}},$.getTotalCodewordsCount=function(e,t){switch(t){case r.L:return a[(e-1)*4+0];case r.M:return a[(e-1)*4+1];case r.Q:return a[(e-1)*4+2];case r.H:return a[(e-1)*4+3];default:return}},$}var ue={},G={},Ue;function At(){if(Ue)return G;Ue=1;const r=new Uint8Array(512),i=new Uint8Array(256);return(function(){let n=1;for(let e=0;e<255;e++)r[e]=n,i[n]=e,n<<=1,n&256&&(n^=285);for(let e=255;e<512;e++)r[e]=r[e-255]})(),G.log=function(n){if(n<1)throw new Error("log("+n+")");return i[n]},G.exp=function(n){return r[n]},G.mul=function(n,e){return n===0||e===0?0:r[i[n]+i[e]]},G}var ze;function kt(){return ze||(ze=1,(function(r){const i=At();r.mul=function(n,e){const t=new Uint8Array(n.length+e.length-1);for(let o=0;o<n.length;o++)for(let s=0;s<e.length;s++)t[o+s]^=i.mul(n[o],e[s]);return t},r.mod=function(n,e){let t=new Uint8Array(n);for(;t.length-e.length>=0;){const o=t[0];for(let l=0;l<e.length;l++)t[l]^=i.mul(e[l],o);let s=0;for(;s<t.length&&t[s]===0;)s++;t=t.slice(s)}return t},r.generateECPolynomial=function(n){let e=new Uint8Array([1]);for(let t=0;t<n;t++)e=r.mul(e,new Uint8Array([1,i.exp(t)]));return e}})(ue)),ue}var ge,Ve;function Tt(){if(Ve)return ge;Ve=1;const r=kt();function i(a){this.genPoly=void 0,this.degree=a,this.degree&&this.initialize(this.degree)}return i.prototype.initialize=function(n){this.degree=n,this.genPoly=r.generateECPolynomial(this.degree)},i.prototype.encode=function(n){if(!this.genPoly)throw new Error("Encoder not initialized");const e=new Uint8Array(n.length+this.degree);e.set(n);const t=r.mod(e,this.genPoly),o=this.degree-t.length;if(o>0){const s=new Uint8Array(this.degree);return s.set(t,o),s}return t},ge=i,ge}var fe={},he={},me={},We;function ut(){return We||(We=1,me.isValid=function(i){return!isNaN(i)&&i>=1&&i<=40}),me}var L={},Oe;function gt(){if(Oe)return L;Oe=1;const r="[0-9]+",i="[A-Z $%*+\\-./:]+";let a="(?:[u3000-u303F]|[u3040-u309F]|[u30A0-u30FF]|[uFF00-uFFEF]|[u4E00-u9FAF]|[u2605-u2606]|[u2190-u2195]|u203B|[u2010u2015u2018u2019u2025u2026u201Cu201Du2225u2260]|[u0391-u0451]|[u00A7u00A8u00B1u00B4u00D7u00F7])+";a=a.replace(/u/g,"\\u");const n="(?:(?![A-Z0-9 $%*+\\-./:]|"+a+`)(?:.|[\r
]))+`;L.KANJI=new RegExp(a,"g"),L.BYTE_KANJI=new RegExp("[^A-Z0-9 $%*+\\-./:]+","g"),L.BYTE=new RegExp(n,"g"),L.NUMERIC=new RegExp(r,"g"),L.ALPHANUMERIC=new RegExp(i,"g");const e=new RegExp("^"+a+"$"),t=new RegExp("^"+r+"$"),o=new RegExp("^[A-Z0-9 $%*+\\-./:]+$");return L.testKanji=function(l){return e.test(l)},L.testNumeric=function(l){return t.test(l)},L.testAlphanumeric=function(l){return o.test(l)},L}var He;function W(){return He||(He=1,(function(r){const i=ut(),a=gt();r.NUMERIC={id:"Numeric",bit:1,ccBits:[10,12,14]},r.ALPHANUMERIC={id:"Alphanumeric",bit:2,ccBits:[9,11,13]},r.BYTE={id:"Byte",bit:4,ccBits:[8,16,16]},r.KANJI={id:"Kanji",bit:8,ccBits:[8,10,12]},r.MIXED={bit:-1},r.getCharCountIndicator=function(t,o){if(!t.ccBits)throw new Error("Invalid mode: "+t);if(!i.isValid(o))throw new Error("Invalid version: "+o);return o>=1&&o<10?t.ccBits[0]:o<27?t.ccBits[1]:t.ccBits[2]},r.getBestModeForData=function(t){return a.testNumeric(t)?r.NUMERIC:a.testAlphanumeric(t)?r.ALPHANUMERIC:a.testKanji(t)?r.KANJI:r.BYTE},r.toString=function(t){if(t&&t.id)return t.id;throw new Error("Invalid mode")},r.isValid=function(t){return t&&t.bit&&t.ccBits};function n(e){if(typeof e!="string")throw new Error("Param is not a string");switch(e.toLowerCase()){case"numeric":return r.NUMERIC;case"alphanumeric":return r.ALPHANUMERIC;case"kanji":return r.KANJI;case"byte":return r.BYTE;default:throw new Error("Unknown mode: "+e)}}r.from=function(t,o){if(r.isValid(t))return t;try{return n(t)}catch{return o}}})(he)),he}var Ke;function Mt(){return Ke||(Ke=1,(function(r){const i=V(),a=dt(),n=ve(),e=W(),t=ut(),o=7973,s=i.getBCHDigit(o);function l(b,g,B){for(let v=1;v<=40;v++)if(g<=r.getCapacity(v,B,b))return v}function u(b,g){return e.getCharCountIndicator(b,g)+4}function m(b,g){let B=0;return b.forEach(function(v){const A=u(v.mode,g);B+=A+v.getBitsLength()}),B}function f(b,g){for(let B=1;B<=40;B++)if(m(b,B)<=r.getCapacity(B,g,e.MIXED))return B}r.from=function(g,B){return t.isValid(g)?parseInt(g,10):B},r.getCapacity=function(g,B,v){if(!t.isValid(g))throw new Error("Invalid QR Code version");typeof v>"u"&&(v=e.BYTE);const A=i.getSymbolTotalCodewords(g),y=a.getTotalCodewordsCount(g,B),I=(A-y)*8;if(v===e.MIXED)return I;const _=I-u(v,g);switch(v){case e.NUMERIC:return Math.floor(_/10*3);case e.ALPHANUMERIC:return Math.floor(_/11*2);case e.KANJI:return Math.floor(_/13);case e.BYTE:default:return Math.floor(_/8)}},r.getBestVersionForData=function(g,B){let v;const A=n.from(B,n.M);if(Array.isArray(g)){if(g.length>1)return f(g,A);if(g.length===0)return 1;v=g[0]}else v=g;return l(v.mode,v.getLength(),A)},r.getEncodedBits=function(g){if(!t.isValid(g)||g<7)throw new Error("Invalid QR Code version");let B=g<<12;for(;i.getBCHDigit(B)-s>=0;)B^=o<<i.getBCHDigit(B)-s;return g<<12|B}})(fe)),fe}var pe={},Qe;function Dt(){if(Qe)return pe;Qe=1;const r=V(),i=1335,a=21522,n=r.getBCHDigit(i);return pe.getEncodedBits=function(t,o){const s=t.bit<<3|o;let l=s<<10;for(;r.getBCHDigit(l)-n>=0;)l^=i<<r.getBCHDigit(l)-n;return(s<<10|l)^a},pe}var ye={},be,Je;function Lt(){if(Je)return be;Je=1;const r=W();function i(a){this.mode=r.NUMERIC,this.data=a.toString()}return i.getBitsLength=function(n){return 10*Math.floor(n/3)+(n%3?n%3*3+1:0)},i.prototype.getLength=function(){return this.data.length},i.prototype.getBitsLength=function(){return i.getBitsLength(this.data.length)},i.prototype.write=function(n){let e,t,o;for(e=0;e+3<=this.data.length;e+=3)t=this.data.substr(e,3),o=parseInt(t,10),n.put(o,10);const s=this.data.length-e;s>0&&(t=this.data.substr(e),o=parseInt(t,10),n.put(o,s*3+1))},be=i,be}var we,Ge;function Ft(){if(Ge)return we;Ge=1;const r=W(),i=["0","1","2","3","4","5","6","7","8","9","A","B","C","D","E","F","G","H","I","J","K","L","M","N","O","P","Q","R","S","T","U","V","W","X","Y","Z"," ","$","%","*","+","-",".","/",":"];function a(n){this.mode=r.ALPHANUMERIC,this.data=n}return a.getBitsLength=function(e){return 11*Math.floor(e/2)+6*(e%2)},a.prototype.getLength=function(){return this.data.length},a.prototype.getBitsLength=function(){return a.getBitsLength(this.data.length)},a.prototype.write=function(e){let t;for(t=0;t+2<=this.data.length;t+=2){let o=i.indexOf(this.data[t])*45;o+=i.indexOf(this.data[t+1]),e.put(o,11)}this.data.length%2&&e.put(i.indexOf(this.data[t]),6)},we=a,we}var xe,Ye;function Ut(){if(Ye)return xe;Ye=1;const r=W();function i(a){this.mode=r.BYTE,typeof a=="string"?this.data=new TextEncoder().encode(a):this.data=new Uint8Array(a)}return i.getBitsLength=function(n){return n*8},i.prototype.getLength=function(){return this.data.length},i.prototype.getBitsLength=function(){return i.getBitsLength(this.data.length)},i.prototype.write=function(a){for(let n=0,e=this.data.length;n<e;n++)a.put(this.data[n],8)},xe=i,xe}var Ce,Ze;function zt(){if(Ze)return Ce;Ze=1;const r=W(),i=V();function a(n){this.mode=r.KANJI,this.data=n}return a.getBitsLength=function(e){return e*13},a.prototype.getLength=function(){return this.data.length},a.prototype.getBitsLength=function(){return a.getBitsLength(this.data.length)},a.prototype.write=function(n){let e;for(e=0;e<this.data.length;e++){let t=i.toSJIS(this.data[e]);if(t>=33088&&t<=40956)t-=33088;else if(t>=57408&&t<=60351)t-=49472;else throw new Error("Invalid SJIS character: "+this.data[e]+`
Make sure your charset is UTF-8`);t=(t>>>8&255)*192+(t&255),n.put(t,13)}},Ce=a,Ce}var Ne={exports:{}},Xe;function Vt(){return Xe||(Xe=1,(function(r){var i={single_source_shortest_paths:function(a,n,e){var t={},o={};o[n]=0;var s=i.PriorityQueue.make();s.push(n,0);for(var l,u,m,f,b,g,B,v,A;!s.empty();){l=s.pop(),u=l.value,f=l.cost,b=a[u]||{};for(m in b)b.hasOwnProperty(m)&&(g=b[m],B=f+g,v=o[m],A=typeof o[m]>"u",(A||v>B)&&(o[m]=B,s.push(m,B),t[m]=u))}if(typeof e<"u"&&typeof o[e]>"u"){var y=["Could not find a path from ",n," to ",e,"."].join("");throw new Error(y)}return t},extract_shortest_path_from_predecessor_list:function(a,n){for(var e=[],t=n;t;)e.push(t),a[t],t=a[t];return e.reverse(),e},find_path:function(a,n,e){var t=i.single_source_shortest_paths(a,n,e);return i.extract_shortest_path_from_predecessor_list(t,e)},PriorityQueue:{make:function(a){var n=i.PriorityQueue,e={},t;a=a||{};for(t in n)n.hasOwnProperty(t)&&(e[t]=n[t]);return e.queue=[],e.sorter=a.sorter||n.default_sorter,e},default_sorter:function(a,n){return a.cost-n.cost},push:function(a,n){var e={value:a,cost:n};this.queue.push(e),this.queue.sort(this.sorter)},pop:function(){return this.queue.shift()},empty:function(){return this.queue.length===0}}};r.exports=i})(Ne)),Ne.exports}var $e;function Wt(){return $e||($e=1,(function(r){const i=W(),a=Lt(),n=Ft(),e=Ut(),t=zt(),o=gt(),s=V(),l=Vt();function u(y){return unescape(encodeURIComponent(y)).length}function m(y,I,_){const d=[];let j;for(;(j=y.exec(_))!==null;)d.push({data:j[0],index:j.index,mode:I,length:j[0].length});return d}function f(y){const I=m(o.NUMERIC,i.NUMERIC,y),_=m(o.ALPHANUMERIC,i.ALPHANUMERIC,y);let d,j;return s.isKanjiModeEnabled()?(d=m(o.BYTE,i.BYTE,y),j=m(o.KANJI,i.KANJI,y)):(d=m(o.BYTE_KANJI,i.BYTE,y),j=[]),I.concat(_,d,j).sort(function(C,N){return C.index-N.index}).map(function(C){return{data:C.data,mode:C.mode,length:C.length}})}function b(y,I){switch(I){case i.NUMERIC:return a.getBitsLength(y);case i.ALPHANUMERIC:return n.getBitsLength(y);case i.KANJI:return t.getBitsLength(y);case i.BYTE:return e.getBitsLength(y)}}function g(y){return y.reduce(function(I,_){const d=I.length-1>=0?I[I.length-1]:null;return d&&d.mode===_.mode?(I[I.length-1].data+=_.data,I):(I.push(_),I)},[])}function B(y){const I=[];for(let _=0;_<y.length;_++){const d=y[_];switch(d.mode){case i.NUMERIC:I.push([d,{data:d.data,mode:i.ALPHANUMERIC,length:d.length},{data:d.data,mode:i.BYTE,length:d.length}]);break;case i.ALPHANUMERIC:I.push([d,{data:d.data,mode:i.BYTE,length:d.length}]);break;case i.KANJI:I.push([d,{data:d.data,mode:i.BYTE,length:u(d.data)}]);break;case i.BYTE:I.push([{data:d.data,mode:i.BYTE,length:u(d.data)}])}}return I}function v(y,I){const _={},d={start:{}};let j=["start"];for(let h=0;h<y.length;h++){const C=y[h],N=[];for(let p=0;p<C.length;p++){const P=C[p],x=""+h+p;N.push(x),_[x]={node:P,lastCount:0},d[x]={};for(let E=0;E<j.length;E++){const w=j[E];_[w]&&_[w].node.mode===P.mode?(d[w][x]=b(_[w].lastCount+P.length,P.mode)-b(_[w].lastCount,P.mode),_[w].lastCount+=P.length):(_[w]&&(_[w].lastCount=P.length),d[w][x]=b(P.length,P.mode)+4+i.getCharCountIndicator(P.mode,I))}}j=N}for(let h=0;h<j.length;h++)d[j[h]].end=0;return{map:d,table:_}}function A(y,I){let _;const d=i.getBestModeForData(y);if(_=i.from(I,d),_!==i.BYTE&&_.bit<d.bit)throw new Error('"'+y+'" cannot be encoded with mode '+i.toString(_)+`.
 Suggested mode is: `+i.toString(d));switch(_===i.KANJI&&!s.isKanjiModeEnabled()&&(_=i.BYTE),_){case i.NUMERIC:return new a(y);case i.ALPHANUMERIC:return new n(y);case i.KANJI:return new t(y);case i.BYTE:return new e(y)}}r.fromArray=function(I){return I.reduce(function(_,d){return typeof d=="string"?_.push(A(d,null)):d.data&&_.push(A(d.data,d.mode)),_},[])},r.fromString=function(I,_){const d=f(I,s.isKanjiModeEnabled()),j=B(d),h=v(j,_),C=l.find_path(h.map,"start","end"),N=[];for(let p=1;p<C.length-1;p++)N.push(h.table[C[p]].node);return r.fromArray(g(N))},r.rawSplit=function(I){return r.fromArray(f(I,s.isKanjiModeEnabled()))}})(ye)),ye}var et;function Ot(){if(et)return ie;et=1;const r=V(),i=ve(),a=St(),n=jt(),e=It(),t=Rt(),o=qt(),s=dt(),l=Tt(),u=Mt(),m=Dt(),f=W(),b=Wt();function g(h,C){const N=h.size,p=t.getPositions(C);for(let P=0;P<p.length;P++){const x=p[P][0],E=p[P][1];for(let w=-1;w<=7;w++)if(!(x+w<=-1||N<=x+w))for(let S=-1;S<=7;S++)E+S<=-1||N<=E+S||(w>=0&&w<=6&&(S===0||S===6)||S>=0&&S<=6&&(w===0||w===6)||w>=2&&w<=4&&S>=2&&S<=4?h.set(x+w,E+S,!0,!0):h.set(x+w,E+S,!1,!0))}}function B(h){const C=h.size;for(let N=8;N<C-8;N++){const p=N%2===0;h.set(N,6,p,!0),h.set(6,N,p,!0)}}function v(h,C){const N=e.getPositions(C);for(let p=0;p<N.length;p++){const P=N[p][0],x=N[p][1];for(let E=-2;E<=2;E++)for(let w=-2;w<=2;w++)E===-2||E===2||w===-2||w===2||E===0&&w===0?h.set(P+E,x+w,!0,!0):h.set(P+E,x+w,!1,!0)}}function A(h,C){const N=h.size,p=u.getEncodedBits(C);let P,x,E;for(let w=0;w<18;w++)P=Math.floor(w/3),x=w%3+N-8-3,E=(p>>w&1)===1,h.set(P,x,E,!0),h.set(x,P,E,!0)}function y(h,C,N){const p=h.size,P=m.getEncodedBits(C,N);let x,E;for(x=0;x<15;x++)E=(P>>x&1)===1,x<6?h.set(x,8,E,!0):x<8?h.set(x+1,8,E,!0):h.set(p-15+x,8,E,!0),x<8?h.set(8,p-x-1,E,!0):x<9?h.set(8,15-x-1+1,E,!0):h.set(8,15-x-1,E,!0);h.set(p-8,8,1,!0)}function I(h,C){const N=h.size;let p=-1,P=N-1,x=7,E=0;for(let w=N-1;w>0;w-=2)for(w===6&&w--;;){for(let S=0;S<2;S++)if(!h.isReserved(P,w-S)){let M=!1;E<C.length&&(M=(C[E]>>>x&1)===1),h.set(P,w-S,M),x--,x===-1&&(E++,x=7)}if(P+=p,P<0||N<=P){P-=p,p=-p;break}}}function _(h,C,N){const p=new a;N.forEach(function(S){p.put(S.mode.bit,4),p.put(S.getLength(),f.getCharCountIndicator(S.mode,h)),S.write(p)});const P=r.getSymbolTotalCodewords(h),x=s.getTotalCodewordsCount(h,C),E=(P-x)*8;for(p.getLengthInBits()+4<=E&&p.put(0,4);p.getLengthInBits()%8!==0;)p.putBit(0);const w=(E-p.getLengthInBits())/8;for(let S=0;S<w;S++)p.put(S%2?17:236,8);return d(p,h,C)}function d(h,C,N){const p=r.getSymbolTotalCodewords(C),P=s.getTotalCodewordsCount(C,N),x=p-P,E=s.getBlocksCount(C,N),w=p%E,S=E-w,M=Math.floor(p/E),z=Math.floor(x/E),ee=z+1,Y=M-z,te=new l(Y);let J=0;const O=new Array(E),Z=new Array(E);let H=0;const R=new Uint8Array(h.buffer);for(let K=0;K<E;K++){const ne=K<S?z:ee;O[K]=R.slice(J,J+ne),Z[K]=te.encode(O[K]),J+=ne,H=Math.max(H,ne)}const D=new Uint8Array(p);let F=0,k,T;for(k=0;k<H;k++)for(T=0;T<E;T++)k<O[T].length&&(D[F++]=O[T][k]);for(k=0;k<Y;k++)for(T=0;T<E;T++)D[F++]=Z[T][k];return D}function j(h,C,N,p){let P;if(Array.isArray(h))P=b.fromArray(h);else if(typeof h=="string"){let M=C;if(!M){const z=b.rawSplit(h);M=u.getBestVersionForData(z,N)}P=b.fromString(h,M||40)}else throw new Error("Invalid data");const x=u.getBestVersionForData(P,N);if(!x)throw new Error("The amount of data is too big to be stored in a QR Code");if(!C)C=x;else if(C<x)throw new Error(`
The chosen QR Code version cannot contain this amount of data.
Minimum version required to store current data is: `+x+`.
`);const E=_(C,N,P),w=r.getSymbolSize(C),S=new n(w);return g(S,C),B(S),v(S,C),y(S,N,0),C>=7&&A(S,C),I(S,E),isNaN(p)&&(p=o.getBestMask(S,y.bind(null,S,N))),o.applyMask(p,S),y(S,N,p),{modules:S,version:C,errorCorrectionLevel:N,maskPattern:p,segments:P}}return ie.create=function(C,N){if(typeof C>"u"||C==="")throw new Error("No input text");let p=i.M,P,x;return typeof N<"u"&&(p=i.from(N.errorCorrectionLevel,i.M),P=u.from(N.version),x=o.from(N.maskPattern),N.toSJISFunc&&r.setToSJISFunction(N.toSJISFunc)),j(C,P,p,x)},ie}var Ee={},_e={},tt;function ft(){return tt||(tt=1,(function(r){function i(a){if(typeof a=="number"&&(a=a.toString()),typeof a!="string")throw new Error("Color should be defined as hex string");let n=a.slice().replace("#","").split("");if(n.length<3||n.length===5||n.length>8)throw new Error("Invalid hex color: "+a);(n.length===3||n.length===4)&&(n=Array.prototype.concat.apply([],n.map(function(t){return[t,t]}))),n.length===6&&n.push("F","F");const e=parseInt(n.join(""),16);return{r:e>>24&255,g:e>>16&255,b:e>>8&255,a:e&255,hex:"#"+n.slice(0,6).join("")}}r.getOptions=function(n){n||(n={}),n.color||(n.color={});const e=typeof n.margin>"u"||n.margin===null||n.margin<0?4:n.margin,t=n.width&&n.width>=21?n.width:void 0,o=n.scale||4;return{width:t,scale:t?4:o,margin:e,color:{dark:i(n.color.dark||"#000000ff"),light:i(n.color.light||"#ffffffff")},type:n.type,rendererOpts:n.rendererOpts||{}}},r.getScale=function(n,e){return e.width&&e.width>=n+e.margin*2?e.width/(n+e.margin*2):e.scale},r.getImageWidth=function(n,e){const t=r.getScale(n,e);return Math.floor((n+e.margin*2)*t)},r.qrToImageData=function(n,e,t){const o=e.modules.size,s=e.modules.data,l=r.getScale(o,t),u=Math.floor((o+t.margin*2)*l),m=t.margin*l,f=[t.color.light,t.color.dark];for(let b=0;b<u;b++)for(let g=0;g<u;g++){let B=(b*u+g)*4,v=t.color.light;if(b>=m&&g>=m&&b<u-m&&g<u-m){const A=Math.floor((b-m)/l),y=Math.floor((g-m)/l);v=f[s[A*o+y]?1:0]}n[B++]=v.r,n[B++]=v.g,n[B++]=v.b,n[B]=v.a}}})(_e)),_e}var nt;function Ht(){return nt||(nt=1,(function(r){const i=ft();function a(e,t,o){e.clearRect(0,0,t.width,t.height),t.style||(t.style={}),t.height=o,t.width=o,t.style.height=o+"px",t.style.width=o+"px"}function n(){try{return document.createElement("canvas")}catch{throw new Error("You need to specify a canvas element")}}r.render=function(t,o,s){let l=s,u=o;typeof l>"u"&&(!o||!o.getContext)&&(l=o,o=void 0),o||(u=n()),l=i.getOptions(l);const m=i.getImageWidth(t.modules.size,l),f=u.getContext("2d"),b=f.createImageData(m,m);return i.qrToImageData(b.data,t,l),a(f,u,m),f.putImageData(b,0,0),u},r.renderToDataURL=function(t,o,s){let l=s;typeof l>"u"&&(!o||!o.getContext)&&(l=o,o=void 0),l||(l={});const u=r.render(t,o,l),m=l.type||"image/png",f=l.rendererOpts||{};return u.toDataURL(m,f.quality)}})(Ee)),Ee}var Pe={},rt;function Kt(){if(rt)return Pe;rt=1;const r=ft();function i(e,t){const o=e.a/255,s=t+'="'+e.hex+'"';return o<1?s+" "+t+'-opacity="'+o.toFixed(2).slice(1)+'"':s}function a(e,t,o){let s=e+t;return typeof o<"u"&&(s+=" "+o),s}function n(e,t,o){let s="",l=0,u=!1,m=0;for(let f=0;f<e.length;f++){const b=Math.floor(f%t),g=Math.floor(f/t);!b&&!u&&(u=!0),e[f]?(m++,f>0&&b>0&&e[f-1]||(s+=u?a("M",b+o,.5+g+o):a("m",l,0),l=0,u=!1),b+1<t&&e[f+1]||(s+=a("h",m),m=0)):l++}return s}return Pe.render=function(t,o,s){const l=r.getOptions(o),u=t.modules.size,m=t.modules.data,f=u+l.margin*2,b=l.color.light.a?"<path "+i(l.color.light,"fill")+' d="M0 0h'+f+"v"+f+'H0z"/>':"",g="<path "+i(l.color.dark,"stroke")+' d="'+n(m,u,l.margin)+'"/>',B='viewBox="0 0 '+f+" "+f+'"',A='<svg xmlns="http://www.w3.org/2000/svg" '+(l.width?'width="'+l.width+'" height="'+l.width+'" ':"")+B+' shape-rendering="crispEdges">'+b+g+`</svg>
`;return typeof s=="function"&&s(null,A),A},Pe}var it;function Qt(){if(it)return Q;it=1;const r=vt(),i=Ot(),a=Ht(),n=Kt();function e(t,o,s,l,u){const m=[].slice.call(arguments,1),f=m.length,b=typeof m[f-1]=="function";if(!b&&!r())throw new Error("Callback required as last argument");if(b){if(f<2)throw new Error("Too few arguments provided");f===2?(u=s,s=o,o=l=void 0):f===3&&(o.getContext&&typeof u>"u"?(u=l,l=void 0):(u=l,l=s,s=o,o=void 0))}else{if(f<1)throw new Error("Too few arguments provided");return f===1?(s=o,o=l=void 0):f===2&&!o.getContext&&(l=s,s=o,o=void 0),new Promise(function(g,B){try{const v=i.create(s,l);g(t(v,o,l))}catch(v){B(v)}})}try{const g=i.create(s,l);u(null,t(g,o,l))}catch(g){u(g)}}return Q.create=i.create,Q.toCanvas=e.bind(null,a.render),Q.toDataURL=e.bind(null,a.renderToDataURL),Q.toString=e.bind(null,function(t,o,s){return n.render(t,s)}),Q}var Jt=Qt();const Gt=Pt(Jt),Yt=r=>{var a,n,e,t;if(!r||typeof r!="object")return[];const i=r.stages??((a=r.data)==null?void 0:a.stages)??((n=r.model)==null?void 0:n.stages)??((e=r.production_model)==null?void 0:e.stages)??((t=r.production_model_data)==null?void 0:t.stages)??[];if(Array.isArray(i))return i;if(i&&typeof i=="object"){const o=Object.values(i);return Array.isArray(o)?o:[]}return[]},Zt=({onSuccess:r,onPlanningChange:i})=>{const a=at(),{productionPlannings:n,dropdownLoading:e,loading:t,validationErrors:o}=st(d=>d.wipLabel),[s,l]=q.useState({production_planning_id:"",stage_id:"",target_quantity:""}),[u,m]=q.useState({}),f=q.useMemo(()=>n.find(d=>String(d.id)===String(s.production_planning_id)),[n,s.production_planning_id]),b=(f==null?void 0:f.total)??(f==null?void 0:f.quantity)??null,g=(f==null?void 0:f.remaining_quantity)??(f==null?void 0:f.remaining_quantity)??null,B=(f==null?void 0:f.total_generated_wip)??(f==null?void 0:f.total_generated_wip)??null,v=n.map(d=>({value:d.id,label:d.name||`Planning #${d.id}`})),A=q.useMemo(()=>Yt(f).map(j=>{const h=(j==null?void 0:j.id)??(j==null?void 0:j.stage_id);if(h==null||h==="")return null;const C=(j==null?void 0:j.name)??(j==null?void 0:j.stage_name)??(j==null?void 0:j.title);return{value:h,label:String(C||`Stage #${h}`)}}).filter(Boolean),[f]),y=(d,j)=>{l(h=>({...h,[d]:j})),u[d]&&m(h=>({...h,[d]:null})),d==="production_planning_id"&&i&&i(j)},I=()=>{const d={};return s.production_planning_id||(d.production_planning_id="Production Planning is required"),s.stage_id||(d.stage_id="Stage is required"),s.target_quantity?!/^\d+$/.test(s.target_quantity)||parseInt(s.target_quantity)<=0?d.target_quantity="Target quantity must be a positive number":g!==null&&parseInt(s.target_quantity)>g&&(d.target_quantity=`Target quantity cannot exceed remaining quantity (${g})`):d.target_quantity="Target quantity is required",m(d),Object.keys(d).length===0},_=d=>{d.preventDefault(),I()&&(a(mt({production_planning_id:s.production_planning_id,stage_id:s.stage_id,target_quantity:parseInt(s.target_quantity)})),l(j=>({...j,target_quantity:"",stage_id:""})),r==null||r())};return c.jsxs("form",{onSubmit:_,className:"space-y-4",children:[c.jsxs("div",{children:[c.jsxs("label",{className:"mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400",children:["Production Planning ",c.jsx("span",{className:"text-error-500",children:"*"})]}),c.jsx(Se,{options:v,placeholder:"Select Production Planning",value:s.production_planning_id,onChange:d=>y("production_planning_id",d),className:u.production_planning_id||o!=null&&o.production_planning_id?"border-error-500":""}),u.production_planning_id&&c.jsx("p",{className:"mt-1.5 text-xs text-error-500",children:u.production_planning_id}),(o==null?void 0:o.production_planning_id)&&c.jsx("p",{className:"mt-1.5 text-xs text-error-500",children:o.production_planning_id})]}),c.jsxs("div",{children:[c.jsxs("label",{className:"mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400",children:["Stage ",c.jsx("span",{className:"text-error-500",children:"*"})]}),c.jsx(Se,{options:A,placeholder:"Select Stage",value:s.stage_id,onChange:d=>y("stage_id",d),className:u.stage_id||o!=null&&o.stage_id?"border-error-500":""}),u.stage_id&&c.jsx("p",{className:"mt-1.5 text-xs text-error-500",children:u.stage_id}),(o==null?void 0:o.stage_id)&&c.jsx("p",{className:"mt-1.5 text-xs text-error-500",children:o.stage_id})]}),c.jsxs("div",{children:[c.jsxs("label",{className:"mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400",children:["Target Quantity ",c.jsx("span",{className:"text-error-500",children:"*"})]}),c.jsx(ht,{type:"text",placeholder:g!==null?`Max: ${g}`:"Enter target quantity",value:s.target_quantity,onChange:d=>y("target_quantity",d.target.value),error:!!u.target_quantity||!!(o!=null&&o.target_quantity)}),u.target_quantity&&c.jsx("p",{className:"mt-1.5 text-xs text-error-500",children:u.target_quantity}),(o==null?void 0:o.target_quantity)&&c.jsx("p",{className:"mt-1.5 text-xs text-error-500",children:o.target_quantity})]}),(b!==null||B!==null)&&c.jsxs("div",{className:"mt-3 grid grid-cols-2 gap-3",children:[b!==null&&c.jsxs("div",{className:"bg-gray-50 dark:bg-gray-800 rounded-lg p-3 border border-gray-200 dark:border-gray-700",children:[c.jsx("p",{className:"text-xs text-gray-500 dark:text-gray-400 mb-1",children:"Total Qty"}),c.jsx("p",{className:"text-lg font-semibold text-gray-900 dark:text-white",children:b})]}),B!==null&&c.jsxs("div",{className:"bg-gray-50 dark:bg-gray-800 rounded-lg p-3 border border-gray-200 dark:border-gray-700",children:[c.jsx("p",{className:"text-xs text-gray-500 dark:text-gray-400 mb-1",children:"Generated"}),c.jsx("p",{className:"text-lg font-semibold text-brand-500",children:B})]})]}),c.jsx("div",{className:"pt-2",children:c.jsx("button",{type:"submit",disabled:t||e,className:"w-full inline-flex items-center justify-center gap-2 rounded-lg bg-brand-500 px-5 py-3 text-sm font-medium text-white shadow-theme-xs hover:bg-brand-600 disabled:bg-brand-300 transition-colors",children:t?c.jsxs(c.Fragment,{children:[c.jsxs("svg",{className:"animate-spin h-4 w-4",viewBox:"0 0 24 24",children:[c.jsx("circle",{className:"opacity-25",cx:"12",cy:"12",r:"10",stroke:"currentColor",strokeWidth:"4",fill:"none"}),c.jsx("path",{className:"opacity-75",fill:"currentColor",d:"M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"})]}),"Creating..."]}):c.jsx(c.Fragment,{children:"Generate WIP Label"})})})]})},Xt=({wipLabels:r,loading:i,onView:a,onDelete:n,onPrintSingle:e})=>i?c.jsx("div",{className:"grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4",children:[1,2,3,4,5,6].map(t=>c.jsx("div",{className:"bg-gray-100 dark:bg-gray-800 rounded-lg h-64 animate-pulse"},t))}):!r||r.length===0?c.jsx("div",{className:"bg-white dark:bg-gray-900 rounded-lg border border-gray-200 dark:border-gray-700 p-8 text-center",children:c.jsx("p",{className:"text-gray-500 dark:text-gray-400",children:"No WIP Labels found"})}):c.jsx("div",{className:"grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4",children:r.map(t=>c.jsx("div",{className:"bg-white dark:bg-gray-900 rounded-lg border border-gray-200 dark:border-gray-700 overflow-hidden hover:shadow-lg transition-shadow",children:c.jsx("div",{className:"p-2",children:c.jsx("div",{className:"flex justify-center items-center mb-3",children:c.jsxs("div",{className:" flex flex-col justify-center items-center dark:bg-gray-800 p-3 rounded-lg",id:`qr-${t.id}`,children:[c.jsx(ct,{value:String(t.wip_code),size:100,level:"M",includeMargin:!1}),c.jsx("div",{className:"text-sm font-semibold text-gray-600 dark:text-white mt-2",children:t.wip_code}),c.jsxs("div",{className:"flex items-center gap-1 mt-2",children:[c.jsx("button",{onClick:()=>a(t),className:"p-2 text-blue-600 hover:bg-blue-50 rounded-lg dark:text-blue-400 dark:hover:bg-blue-900/20",title:"View Details",children:c.jsx(Bt,{className:"w-4 h-4"})}),c.jsx("button",{onClick:()=>e(t),className:"p-2 text-green-600 hover:bg-green-50 rounded-lg dark:text-green-400 dark:hover:bg-green-900/20",title:"Print QR Code",children:c.jsx(Be,{className:"w-4 h-4"})}),c.jsx("button",{onClick:()=>n(t.id),className:"p-2 text-red-600 hover:bg-red-50 rounded-lg dark:text-red-400 dark:hover:bg-red-900/20",title:"Delete",children:c.jsx(pt,{className:"w-4 h-4"})})]})]})})})},t.id))}),$t=({isOpen:r,onClose:i,wipLabel:a,onPrint:n})=>{if(!a)return null;const e=()=>{const t=document.getElementById("printable-qr-detail"),o=window.open("","_blank");o.document.write(`
      <!DOCTYPE html>
      <html>
        <head>
          <title>Print WIP Label - ${a.id}</title>
          <style>
            body {
              font-family: Arial, sans-serif;
              display: flex;
              justify-content: center;
              align-items: center;
              min-height: 100vh;
              margin: 0;
            }
            .qr-container {
              text-align: center;
              padding: 10px;
              border: 2px solid #000;
              border-radius: 8px;
              font-size: 16px;
            }
            .wip-id {
              font-size: 16px;
              font-weight: bold;
              margin-bottom: 20px;
            }
            @media print {
              body { padding: 0; }
              .qr-container { border: 2px solid #000; }
            }
          </style>
        </head>
        <body>
          <div class="qr-container">
            ${(t==null?void 0:t.innerHTML)||""}
          </div>
          <script>
            window.onload = function() {
              window.print();
              window.close();
            };
          <\/script>
        </body>
      </html>
    `),o.document.close()};return c.jsx(lt,{isOpen:r,onClose:i,className:"max-w-md p-6",children:c.jsxs("div",{className:"text-center",children:[c.jsx("h2",{className:"text-xl font-semibold text-gray-800 dark:text-white mb-6",children:"WIP Label Details"}),c.jsxs("div",{id:"printable-qr-detail",className:"flex flex-col items-center gap-4",children:[c.jsxs("div",{className:"p-4 bg-white rounded-lg border-2 border-gray-200",children:[c.jsx(ct,{value:String(a.wip_code),size:150,level:"H",includeMargin:!0}),c.jsx("div",{className:"text-xs text-gray-500 dark:text-gray-400 wip-id",children:a==null?void 0:a.wip_code})]}),"."]}),c.jsxs("div",{className:"mt-6 flex justify-center gap-3",children:[c.jsxs("button",{onClick:e,className:"inline-flex items-center justify-center gap-2 rounded-lg bg-brand-500 px-5 py-3 text-sm font-medium text-white shadow-theme-xs hover:bg-brand-600 transition-colors",children:[c.jsx(Be,{className:"w-4 h-4"}),"Print QR Code"]}),c.jsx("button",{onClick:i,className:"inline-flex items-center justify-center gap-2 rounded-lg bg-gray-100 px-5 py-3 text-sm font-medium text-gray-700 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700 transition-colors",children:"Close"})]})]})})},en=({isOpen:r,onClose:i,onConfirm:a,loading:n})=>c.jsxs(lt,{isOpen:r,onClose:i,className:"max-w-sm p-6",children:[c.jsx("h2",{className:"text-xl font-semibold mb-4 text-gray-800 dark:text-white",children:"Confirm Delete"}),c.jsx("p",{className:"text-gray-600 dark:text-gray-400 mb-6",children:"Are you sure you want to delete this WIP Label? This action cannot be undone."}),c.jsxs("div",{className:"flex justify-end gap-3",children:[c.jsx(je,{variant:"outline",onClick:i,children:"Cancel"}),c.jsx(je,{onClick:a,className:"!bg-red-500 hover:!bg-red-600",children:n?"Deleting...":"Delete"})]})]}),tn=(r,i)=>{const[a,n]=q.useState(r);return q.useEffect(()=>{const e=setTimeout(()=>n(r),i);return()=>clearTimeout(e)},[r,i]),a},ot=async(r,i=150)=>{try{return await Gt.toDataURL(r,{width:i,margin:2,color:{dark:"#000000",light:"#FFFFFF"}})}catch(a){return console.error("QR generation error:",a),null}};function cn(){const r=at(),{wipLabels:i,total:a,offset:n,limit:e,loading:t,error:o,success:s,validationErrors:l,wipLabelDetail:u,detailLoading:m,productionPlannings:f,dropdownLoading:b}=st(R=>R.wipLabel),[g,B]=q.useState(""),[v,A]=q.useState(""),[y,I]=q.useState(null),[_,d]=q.useState(!1),[j,h]=q.useState(null),[C,N]=q.useState(null),[p,P]=q.useState(!1),[x,E]=q.useState(null),w=q.useRef(!1),S=tn(g,300);q.useEffect(()=>{A(S)},[S]),q.useEffect(()=>()=>{r(yt())},[r]),q.useEffect(()=>{l===null&&o===null&&E(null)},[l,o]),q.useEffect(()=>{o&&E(o)},[o]),q.useEffect(()=>{if(s&&!_&&!w.current){w.current=!0;const R=s;r(bt()),Ie.success(R),setTimeout(()=>{w.current=!1},100)}},[s,_]);const M=q.useCallback(()=>{y&&r(X({search:v,limit:e,offset:n,production_planning_id:y}))},[v,e,n,y]);q.useEffect(()=>{M()},[M]),q.useEffect(()=>{r(wt())},[r]);const z=q.useCallback(R=>{I(R||null),R||r(xt())},[r]),ee=R=>{y&&r(X({search:v,limit:e,offset:R,production_planning_id:y}))},Y=R=>{y&&r(X({search:v,limit:R,offset:0,production_planning_id:y}))},te=R=>{h(R),d(!0)},J=()=>{j&&r(_t(j)),d(!1),h(null)},O=R=>{N(R),P(!0)},Z=async()=>{if(i.length===0){Ie.error("No WIP Labels to print");return}const R=await Promise.all(i.map(async k=>{const T=await ot(String(k.wip_code),120);return{wip_code:k.wip_code,qrDataUrl:T}})),D={};R.forEach(k=>{D[k.wip_code]=k.qrDataUrl});const F=window.open("","_blank");F.document.write(`
      <!DOCTYPE html>
      <html>
        <head>
          <title>Print All WIP Labels</title>
          <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body {
              font-family: Arial, sans-serif;
              background: #f5f5f5;
              padding: 20px;
            }
            .header {
              text-align: center;
              margin-bottom: 30px;
              padding: 20px;
            }
            .header h1 {
              font-size: 24px;
              color: #333;
              margin-bottom: 5px;
            }
            .header p {
              color: #666;
              font-size: 14px;
            }
            .print-grid {
              display: grid;
              grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
              gap: 20px;
              max-width: 1200px;
              margin: 0 auto;
            }
            .qr-card {
              background: white;
              border: 2px solid #333;
              border-radius: 8px;
              padding: 15px;
              text-align: center;
              page-break-inside: avoid;
            }
            .qr-card .planning-name {
              font-size: 11px;
              font-weight: bold;
              color: #333;
              margin-bottom: 8px;
              text-transform: uppercase;
              letter-spacing: 0.5px;
            }
            .qr-card .target-qty {
              font-size: 10px;
              color: #666;
              margin-bottom: 10px;
            }
            .qr-card .qr-image {
              margin: 0 auto 10px;
            }
            .qr-card .wip-id {
              font-size: 14px;
              font-weight: bold;
              color: #333;
              margin-top: 8px;
            }
            @media print {
              body {
                background: white;
                padding: 10px;
              }
              .header {
                display: none;
              }
              .qr-card {
                border: 2px solid #000;
              }
            }
          </style>
        </head>
        <body>
          <div class="header">
            <h1>WIP Labels</h1>
            <p>Total: ${i.length} labels</p>
          </div>
          <div class="print-grid">
            ${i.map(k=>`
                  <div class="qr-card">
                    ${D[k.wip_code]?`<img src="${D[k.wip_code]}" alt="QR Code" class="qr-image" />`:'<div style="width:120px;height:120px;background:#eee;margin:0 auto;"></div>'}
                    <div class="wip-id"> ${k.wip_code}</div>
                  </div>
                `).join("")}
          </div>
          <script>
            window.onload = function() {
              window.print();
            };
          <\/script>
        </body>
      </html>
    `),F.document.close()},H=async R=>{var k;(k=R.production_planning)!=null&&k.name||R.production_planning_name||`${R.production_planning_id}`;const D=await ot(String(R.id),200),F=window.open("","_blank");F.document.write(`
      <!DOCTYPE html>
      <html>
        <head>
          <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body {
              font-family: Arial, sans-serif;
              display: flex;
              justify-content: center;
              align-items: center;
              min-height: 100vh;
              background: #f5f5f5;
            }
            .qr-container {
              background: white;
              padding: 40px;
              border: 1px solid #333;
              border-radius: 12px;
              text-align: center;
              max-width: 350px;
              width: 90%;
            }
            .planning-name {
              font-size: 14px;
              font-weight: bold;
              color: #333;
              margin-bottom: 10px;
              text-transform: uppercase;
              letter-spacing: 0.5px;
            }
            .target-qty {
              font-size: 12px;
              color: #666;
              margin-bottom: 20px;
            }
            .qr-image {
              margin: 0 auto 20px;
            }
            .wip-id {
              font-size: 14px;
              font-weight: bold;
              color: #2563eb;
              margin-bottom: 10px;
            }
            .info-row {
              display: flex;
              justify-content: space-between;
              padding: 8px 0;
              border-top: 1px solid #eee;
              margin-top: 15px;
            }
            .info-label {
              font-size: 11px;
              color: #666;
              text-transform: uppercase;
            }
            .info-value {
              font-size: 12px;
              font-weight: 600;
              color: #333;
            }
            @media print {
              body {
                background: white;
              }
              .qr-container {
                border: 3px solid #000;
                box-shadow: none;
              }
            }
          </style>
        </head>
        <body>
          <div class="qr-container">
            ${D?`<img src="${D}" alt="QR Code" class="qr-image" />`:""}
            <div class="wip-id"> ${R.wip_code}</div>
          </div>
          <script>
            window.onload = function() {
              window.print();
              setTimeout(function() { window.close(); }, 500);
            };
          <\/script>
        </body>
      </html>
    `),F.document.close()};return c.jsxs(c.Fragment,{children:[c.jsx(Ct,{title:"WIP Generation | Trace Master"}),c.jsxs("div",{className:"p-6",children:[c.jsxs("div",{className:"mb-6",children:[c.jsx("h1",{className:"text-2xl font-semibold text-gray-800 dark:text-white",children:"WIP Generation"}),c.jsx("p",{className:"text-gray-500 dark:text-gray-400",children:"Generate and manage WIP Labels for production planning"})]}),c.jsxs("div",{className:"grid grid-cols-1 lg:grid-cols-3 gap-6 mb-6",children:[c.jsx("div",{className:"lg:col-span-1",children:c.jsxs("div",{className:"bg-white dark:bg-gray-900 rounded-lg border border-gray-200 dark:border-gray-700 p-6 h-full",children:[c.jsx("h2",{className:"text-lg font-semibold text-gray-800 dark:text-white mb-4",children:"Generate New WIP Label"}),c.jsx(Zt,{onPlanningChange:z,onSuccess:()=>{y&&r(X({search:g,limit:e,offset:0,production_planning_id:y}))}})]})}),c.jsx("div",{className:"lg:col-span-2",children:c.jsxs("div",{className:"bg-white dark:bg-gray-900 rounded-lg border border-gray-200 dark:border-gray-700 p-6",children:[c.jsxs("div",{className:"flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6",children:[c.jsx("h2",{className:"text-lg font-semibold text-gray-800 dark:text-white",children:"WIP Labels"}),c.jsxs("div",{className:"flex flex-col sm:flex-row gap-3 w-full sm:w-auto",children:[c.jsxs("div",{className:"relative",children:[c.jsx(Nt,{className:"absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400"}),c.jsx("input",{type:"text",placeholder:"Search WIP Labels...",value:g,onChange:R=>B(R.target.value),className:"h-10 pl-9 pr-4 w-full sm:w-64 appearance-none rounded-lg border border-gray-300 bg-transparent text-sm shadow-theme-xs placeholder:text-gray-400 focus:border-brand-300 focus:outline-hidden focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30 dark:focus:border-brand-800"})]}),c.jsxs("button",{onClick:Z,disabled:i.length===0,className:"inline-flex items-center justify-center gap-2 rounded-lg bg-green-500 px-4 py-2.5 text-sm font-medium text-white shadow-theme-xs hover:bg-green-600 disabled:bg-gray-300 disabled:cursor-not-allowed transition-colors whitespace-nowrap",children:[c.jsx(Be,{className:"w-4 h-4"}),"Print All QR Codes"]})]})]}),x&&c.jsx("div",{className:"mb-4 p-4 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-lg",children:c.jsx("p",{className:"text-sm text-red-600 dark:text-red-400",children:x})}),y?c.jsxs(c.Fragment,{children:[c.jsx(Xt,{wipLabels:i,loading:t,onView:O,onDelete:te,onPrintSingle:H}),c.jsx(Et,{isCardView:!0,total:a,limit:e,offset:n,onPageChange:ee,onLimitChange:Y})]}):c.jsxs("div",{className:"flex flex-col items-center justify-center py-12 text-gray-500 dark:text-gray-400",children:[c.jsx("p",{className:"text-lg font-medium",children:"No WIP found"}),c.jsx("p",{className:"text-sm mt-1",children:"Please select a Production Planning"})]})]})})]}),c.jsx(en,{isOpen:_,onClose:()=>d(!1),onConfirm:J,loading:t}),c.jsx($t,{isOpen:p,onClose:()=>P(!1),wipLabel:C,onPrint:H})]})]})}export{cn as default};
