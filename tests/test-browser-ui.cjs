'use strict';
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {JSDOM} = require('jsdom');
const root = path.resolve(__dirname, '..');
let checks = 0;
function check(value, message) { assert.ok(value, message); checks++; }
const markup = `<!doctype html><html lang="de"><body>
<form id="mnvtp-activation"><input id="mnvtp-code"></form>
<div data-mnvtp-qr="https://example.test/activate/#einladung=ABCDEFGHJKLMNPQR"></div>
<div class="mnvtp-portal"><nav class="mnvtp-nav">
<a href="#mnvtp-profile">Vertrag</a><a href="#mnvtp-documents">Dokumente</a><a href="#mnvtp-messages">Anliegen</a></nav>
<details class="mnvtp-user-menu"><summary>Person</summary><a href="#mnvtp-account-profile">Profil</a><a href="#mnvtp-account-settings">Einstellungen</a></details>
<section id="mnvtp-profile">Vertrag</section><section id="mnvtp-documents">
<select id="mnvtp-document-type"><option value="">Alle</option><option value="vertrag">Vertrag</option></select>
<input id="mnvtp-document-search"><span id="mnvtp-document-result"></span>
<table id="mnvtp-document-table"><thead><tr><th aria-sort="none"><button data-mnvtp-sort="0">Titel</button></th></tr></thead><tbody>
<tr data-category="sonstiges"><td>Zeta</td></tr><tr data-category="vertrag"><td>Alpha</td></tr></tbody></table>
</section><section id="mnvtp-messages">Anliegen</section><section id="mnvtp-account-profile">
<form id="mnvtp-email-confirmation" hidden><input name="email_token"><button>Bestätigen</button></form><button id="mnvtp-email-dismiss">Abbrechen</button>
</section><section id="mnvtp-account-settings">Einstellungen</section></div></body></html>`;
async function open(fragment) {
 const dom = new JSDOM(markup, {url:'https://example.test/mieterportal/'+fragment,runScripts:'outside-only',pretendToBeVisual:true});
 const w=dom.window; w.MietnivoPortalI18n={documentCount:'Shown %1$d of %2$d',locale:'de-DE'}; w.scrollTo=()=>{}; w.HTMLElement.prototype.scrollIntoView=()=>{};
 const errors=[]; w.addEventListener('error',e=>errors.push(e.error));
 const ready=new Promise(resolve=>w.document.addEventListener('DOMContentLoaded',resolve,{once:true}));
 for(const name of ['token-bootstrap.js','qrcode.js','portal.js'])w.eval(fs.readFileSync(path.join(root,'assets',name),'utf8'));
 await ready;
 check(errors.length===0,'Scripts run without browser errors');
 return dom;
}
(async()=>{
 let dom=await open('#einladung=ABCDEFGHJKLMNPQR');let w=dom.window,d=w.document;
 check(d.getElementById('mnvtp-code').value==='ABCDEFGHJKLMNPQR','Invitation token reaches form after early URL stripping');
 check(!w.location.href.includes('ABCDEFGHJKLMNPQR'),'Bearer invitation absent from URL');
 check(d.querySelector('[data-mnvtp-qr] svg')!==null,'Invitation QR renders using actual local library');
 d.querySelector('a[href="#mnvtp-documents"]').click();
 check(!d.getElementById('mnvtp-documents').hidden && d.getElementById('mnvtp-profile').hidden,'Tab selects only documents');
 const button=d.querySelector('[data-mnvtp-sort]'),body=d.querySelector('tbody');button.click();
 check(body.rows[0].textContent==='Alpha','Ascending document sort uses declared column');button.click();
 check(body.rows[0].textContent==='Zeta','Second click reverses document sort');
 const type=d.getElementById('mnvtp-document-type');type.value='vertrag';type.dispatchEvent(new w.Event('change'));
 check(Array.from(body.rows).filter(r=>!r.hidden).length===1,'Document type filter works');
 check(d.getElementById('mnvtp-document-result').textContent==='Shown 1 of 2','Document counter consumes the localized format');
 const search=d.getElementById('mnvtp-document-search');search.value='missing';search.dispatchEvent(new w.Event('input'));
 check(Array.from(body.rows).every(r=>r.hidden),'Text filter combines with type');
 d.querySelector('.mnvtp-user-menu a').click();
 check(!d.getElementById('mnvtp-account-profile').hidden && d.getElementById('mnvtp-documents').hidden,'Profile dropdown opens dedicated panel');
 dom.window.close();
 const token='a'.repeat(64);dom=await open('#email-bestaetigen='+token);w=dom.window;d=w.document;
 check(!w.location.href.includes(token),'Email confirmation token absent from URL');
 const form=d.getElementById('mnvtp-email-confirmation');
 check(!form.hidden && form.elements.email_token.value===token,'Confirmation token safely reaches own form');
 check(!d.getElementById('mnvtp-account-profile').hidden,'Confirmation opens account profile');
 d.getElementById('mnvtp-email-dismiss').click();
 check(form.hidden && w.sessionStorage.getItem('mnvtpEmailConfirmation')===null,'Dismissal clears confirmation token');
 dom.window.close(); console.log(`${checks} DOM interaction checks passed.`);
})().catch(error=>{console.error(error);process.exitCode=1;});
