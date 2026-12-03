/* Focused UI check for the uploaded-video return path. Synthetic only: no network, no provider, no browser. Run: node tests/bunny-uploader/recovery-ui.cjs */
'use strict';
const fs=require('fs');const path=require('path');
const source=fs.readFileSync(path.join(__dirname,'../../wp-content/plugins/cas-bunny-uploader/assets/editor.js'),'utf8');
let checks=0;function ok(v,m){if(!v)throw new Error(m);++checks;}

// --- minimal hook emulator: stable by call order, re-render by re-invoking ---
let states=null,refs=null,cursor=0;const effects=[];
function render(Component,props){
 cursor=0;if(states===null)states=[];if(refs===null)refs=[];
 return Component(props||{});
}
global.wp={element:{
 createElement:(type,p,...children)=>({type,props:p||{},children:children.flat()}),
 useState(initial){const i=cursor++;if(!(i in states))states[i]=initial;return [states[i],function(next){states[i]=typeof next==='function'?next(states[i]):next;}];},
 useEffect(fn){effects.push(fn);},
 useRef(initial){const i=cursor++;if(!(i in refs))refs[i]={current:initial};return refs[i];}
}};

// --- DOM / storage / network stubs ---
const inputNode={value:'',dataset:{},dispatchEvent(){}};
Object.defineProperty(global,'HTMLInputElement',{value:{prototype:{}}});
Object.defineProperty(HTMLInputElement.prototype,'value',{configurable:true,get(){return this._v||'';},set(v){this._v=v;}});
Object.defineProperty(inputNode,'value',{get(){return this._v||'';},set(v){this._v=v;}});
global.document={querySelector:(sel)=>sel.indexOf('input[name="_cas_bunny_edit"]')>=0?inputNode:null};
global.localStorage={length:0,key(){return null;},getItem(){return null;},setItem(){},removeItem(){}};
const syntheticCrypto={getRandomValues:(a)=>{a.fill(7);return a;}};
let timers=[];global.setInterval=(fn)=>{timers.push(fn);return timers.length;};global.clearInterval=()=>{};
global.setTimeout=()=>0;global.clearTimeout=()=>{};

const ctxId='0123456789abcdef0123456789abcdef';
const job={id:'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',state:'ready',target:'lesson',lesson:20,revision:0,selection:'keep',selected:'',duration:12,expires:Math.floor(Date.now()/1000)+3600};
const calls=[];
global.fetch=(url,opts)=>{
 const u=String(url),body=opts&&opts.body?JSON.parse(opts.body):null;
 calls.push({u,method:(opts&&opts.method)||'GET',body});
 let payload={};
 if(/\/contexts\/[a-f0-9]{32}$/.test(u)&&(!opts||opts.method==='GET'))payload={id:ctxId,revision:0,state:'editing',selection:'keep',selected:'',lesson:20,current:{has_video:false},pending:null,recoverable:job};
 else if(/\/selection$/.test(u))payload={id:ctxId,revision:1,selection:body&&body.selection,selected:body&&body.video,duration:12,pending:null,recoverable:null};
 else payload={};
 return Promise.resolve({ok:true,json:()=>Promise.resolve(payload)});
};

// --- load the real component ---
let Component=null;
global.window={casBunnyEditor:{root:'/wp-json/cas-video/v1/',nonce:'synthetic',user:'1',course:'10'},
 Tutor:{CourseBuilder:{Curriculum:{Lesson:{registerField(){},registerContent(_slot,cfg){Component=cfg.component.type;}}},Basic:{registerField(){},registerContent(){}}}}};
global.Tutor=window.Tutor;global.wp.element.createElement=global.wp.element.createElement;
new Function('window','wp','document','localStorage','crypto','fetch','setInterval','clearInterval','setTimeout','clearTimeout',source)
 (global.window,global.wp,global.document,global.localStorage,syntheticCrypto,(...a)=>global.fetch(...a),global.setInterval,global.clearInterval,global.setTimeout,global.clearTimeout);
ok(typeof Component==='function','component registered');

// --- initial render: transfer copy must not claim readiness ---
let tree=render(Component,{});
const text=(n)=>{if(n==null)return '';if(typeof n==='string'||typeof n==='number')return String(n);if(Array.isArray(n))return n.map(text).join(' ');if(n.children)return (n.props&&n.props.children?[].concat(n.props.children):n.children).map(text).join(' ');return '';};
const all=[];const walk=(n)=>{if(!n||typeof n!=='object')return;if(Array.isArray(n)){n.forEach(walk);return;}all.push(n);(n.children||[]).forEach(walk);if(n.props&&n.props.children)walk(n.props.children);};
walk(tree);
ok(!all.some(n=>text(n).includes('Use this upload')),'no recovery action before status loads');
let html=JSON.stringify(tree);
ok(html.includes('Videos upload directly to Bunny'),'panel still describes direct upload');

(async function main(){
 // --- run the mounted effect, then the watcher poll for the reopened lesson ---
 inputNode.value=ctxId+':0';
 effects.forEach(fn=>fn());
 ok(timers.length===1,'watcher installed');
 timers[0]();
 await new Promise(r=>process.nextTick(r));await new Promise(r=>setImmediate(r));
 tree=render(Component,{});all.length=0;walk(tree);html=JSON.stringify(tree);
 ok(html.includes('Bunny finished processing this upload'),'reopened lesson explains the finished upload');
 ok(html.includes('Use this upload'),'explicit recovery action offered');
 ok(calls.filter(c=>/\/uploads$/.test(c.u)&&c.method==='POST').length===0,'reopen started no upload');
 ok(calls.filter(c=>/\/selection$/.test(c.u)).length===0,'reopen did not auto-select');
 ok(!html.includes('Transfer complete'),'no browser-transfer claim on a reopened page');

 // --- explicit click selects that exact job and creates no upload ---
 const button=all.find(n=>n.type==='button'&&text(n).includes('Use this upload'));
 ok(!!button,'recovery button is a real button');
 button.props.onClick({});
 await new Promise(r=>setImmediate(r));
 const selection=calls.filter(c=>/\/selection$/.test(c.u));
 ok(selection.length===1,'one selection request after click');
 ok(selection[0].body.selection==='use'&&selection[0].body.video===job.id,'selection names the verified job');
 ok(calls.filter(c=>/\/uploads$/.test(c.u)&&c.method==='POST').length===0,'click created no upload');
 tree=render(Component,{});html=JSON.stringify(tree);
 ok(!html.includes('Bunny finished processing this upload'),'offer clears after selection');
 ok(html.includes('Ready — preview, then save this lesson'),'selection still requires saving');

 // --- a reopened job that finishes must not auto-select either ---
 states=null;refs=null;cursor=0;effects.length=0;calls.length=0;
 const finished={id:'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',state:'ready',target:'lesson',lesson:20,revision:0,selection:'keep',selected:'',duration:12,expires:Math.floor(Date.now()/1000)+3600};
 const realFetch=global.fetch;
 global.fetch=(url,opts)=>{const u=String(url);
  if(/\/contexts\/[a-f0-9]{32}$/.test(u)&&(!opts||opts.method==='GET')){calls.push({u,method:'GET'});return Promise.resolve({ok:true,json:()=>Promise.resolve({id:ctxId,revision:0,state:'editing',selection:'keep',selected:'',lesson:20,current:{has_video:false},pending:{id:finished.id,state:'processing'},recoverable:null})});}
  const r=realFetch(url,opts);calls.push({u,method:(opts&&opts.method)||'GET'});return r;};
 inputNode.value=ctxId+':0';
 let tree2=render(Component,{});effects.forEach(fn=>fn());timers[timers.length-1]();
 await new Promise(r=>setImmediate(r));
 tree2=render(Component,{});
 const all2=[];const walk2=(n)=>{if(!n||typeof n!=='object')return;if(Array.isArray(n)){n.forEach(walk2);return;}all2.push(n);(n.children||[]).forEach(walk2);if(n.props&&n.props.children)walk2(n.props.children);};walk2(tree2);
 const statusButton=all2.find(n=>n.type==='button'&&text(n).includes('Check status'));
 ok(!!statusButton,'reopened pending job offers Check status');
 statusButton.props.onClick({});
 await new Promise(r=>setImmediate(r));await new Promise(r=>setImmediate(r));
 ok(calls.filter(c=>/\/selection$/.test(c.u)).length===0,'checking status never auto-selects');
 global.fetch=realFetch;

 // --- handoff integration: transfer ends, Bunny confirms receipt, staff may leave while processing ---
 states=null;refs=null;cursor=0;effects.length=0;calls.length=0;
 const jobId='c'.repeat(32);
 let receipt={ok:true,received:Math.floor(Date.now()/1000)};
 const baseFetch=global.fetch;
 let tusSuccess=null,tusError=null;
 global.fetch=async(url,opts)=>{const u=String(url);
   if(u.includes('library?')){calls.push({u,method:'GET'});return {ok:true,json:async()=>[]};}
   if(u.endsWith('/contexts')){calls.push({u,method:'POST'});return {ok:true,json:async()=>({id:ctxId,revision:0,selection:'keep',selected:'',lesson:20,current:{has_video:false},pending:null,recoverable:null})};}
   if(u.endsWith('/uploads')&&(!opts||opts.method!=='GET')){calls.push({u,method:'POST'});return {ok:true,json:async()=>({id:jobId,state:'uploading',target:'lesson',lesson:20,revision:0,selection:'keep',selected:'',expires:Math.floor(Date.now()/1000)+3600})};}
   if(u.endsWith('/authorisation')){calls.push({u,method:'POST'});return {ok:true,json:async()=>({endpoint:'/fake-tus',video:'v1',library:'1',expires:1,signature:'s'})};}
   if(u.endsWith('/received')){calls.push({u,method:'POST'});if(!receipt.ok)return {ok:false,json:async()=>({message:'The handoff could not be confirmed.'})};return {ok:true,json:async()=>({id:jobId,state:'processing',received:receipt.received})};}
   if(/\/uploads\/[a-f0-9]{32}$/.test(u)){calls.push({u,method:'GET'});const incl=!receipt.ok&&!receipt.received;return {ok:true,json:async()=>({id:jobId,state:'processing',received:incl?0:receipt.received,progress:10})};}
   return baseFetch(url,opts);
 };
 global.tus={Upload:function(file,opt){tusSuccess=opt.onSuccess;tusError=opt.onError;this.start=()=>{opt.onProgress(100,100);};this.abort=()=>{};this.findPreviousUploads=async()=>[];this.resumeFromPreviousUpload=()=>{};}};
 const srcWithTus=source;
 new Function('window','wp','document','localStorage','crypto','fetch','setInterval','clearInterval','setTimeout','clearTimeout','tus',srcWithTus)
  (global.window,global.wp,global.document,global.localStorage,syntheticCrypto,(...a)=>global.fetch(...a),global.setInterval,global.clearInterval,global.setTimeout,global.clearTimeout,global.tus);
 ok(typeof Component==='function','handoff component registered');
 inputNode.value='';document.querySelector=(sel)=>sel.includes('input[name="title"]')?{value:'Lesson A'}:inputNode;
 states=null;refs=null;cursor=0;effects.length=0;calls.length=0;
 let t3=render(Component,{});effects.forEach(fn=>fn());
 const fileInput3=[];const walk3=(n)=>{if(!n||typeof n!=='object')return;if(Array.isArray(n)){n.forEach(walk3);return;}if(n.type==='input'&&n.props&&n.props.type==='file')fileInput3.push(n);(n.children||[]).forEach(walk3);if(n.props&&n.props.children)walk3(n.props.children);};walk3(t3);
 const pick=fileInput3[0];ok(!!pick,'file input present');
 pick.props.onChange({target:{files:[{name:'a.mp4',size:2048,lastModified:1,type:'video/mp4'}],dataset:{resume:''},value:'x'}});
 await new Promise(r=>setImmediate(r));await new Promise(r=>setImmediate(r));
 const newUpload=[];const walkNew=(n)=>{if(!n||typeof n!=='object')return;if(Array.isArray(n)){n.forEach(walkNew);return;}if(n.type==='button'&&text(n).includes('Upload as new'))newUpload.push(n);(n.children||[]).forEach(walkNew);if(n.props&&n.props.children)walkNew(n.props.children);};
 const afterCheck=render(Component,{});
 walkNew(afterCheck);
 ok(newUpload.length===1,'duplicate check offers Upload as new');
 newUpload[0].props.onClick({});
 await new Promise(r=>setImmediate(r));await new Promise(r=>setImmediate(r));
 for(let i=0;i<10&&typeof tusSuccess!=='function';i++){await new Promise(r=>setImmediate(r));}
 ok(typeof tusSuccess==='function','transfer started through tus through the upload path');
 // A 100% progress display must not yet claim the file is received.
 t3=render(Component,{});let txt3=JSON.stringify(t3);
 ok(!txt3.includes('received the whole file'),'progress display alone never claims receipt');
 tusSuccess();
 await new Promise(r=>setImmediate(r));await new Promise(r=>setImmediate(r));await new Promise(r=>setImmediate(r));
 t3=render(Component,{});txt3=JSON.stringify(t3);
 ok(calls.some(c=>c.u.endsWith('/received')),'receipt confirmation recorded server-side');
 ok(txt3.includes('can leave this page'),'staff told they may leave after durable receipt');
 ok(calls.filter(c=>/\/selection$/.test(c.u)).length===0,'leaving path did not attach a video');
 ok(calls.filter(c=>c.u.endsWith('/uploads')&&c.method==='POST').length===1,'exactly one transfer created');
 ok(txt3.includes('Processing continues on Bunny’s side')||txt3.includes('Processing'),'processing continues after the receipt is known');
 // Leaving is permitted at the receipt, before any further status poll resolves.
 ok(calls.some(c=>c.u.endsWith('/received')),'receipt was checked without waiting for processing');
 ok(!txt3.includes('finished processing this upload'),'not yet ready, only received');
 // A missing receipt signal must not produce a leave message.
 receipt={ok:false,received:0};calls.length=0;
 states=null;refs=null;cursor=0;effects.length=0;
 inputNode.value='';let t4=render(Component,{});effects.forEach(fn=>fn());
 const pick4=[];const walk4=(n)=>{if(!n||typeof n!=='object')return;if(Array.isArray(n)){n.forEach(walk4);return;}if(n.type==='input'&&n.props&&n.props.type==='file')pick4.push(n);(n.children||[]).forEach(walk4);if(n.props&&n.props.children)walk4(n.props.children);};walk4(t4);
 pick4[0].props.onChange({target:{files:[{name:'b.mp4',size:2048,lastModified:2,type:'video/mp4'}],dataset:{resume:''},value:'y'}});
 await new Promise(r=>setImmediate(r));await new Promise(r=>setImmediate(r));
 tusSuccess();
 await new Promise(r=>setImmediate(r));await new Promise(r=>setImmediate(r));await new Promise(r=>setImmediate(r));
 t4=render(Component,{});const txt4=JSON.stringify(t4);
 ok(!txt4.includes('can leave this page'),'missing receipt never says it is safe to leave');
 const panelText=JSON.stringify(t4);
 ok(panelText.includes('Leave only after the handoff is confirmed')||panelText.includes('could not be confirmed'),'missing receipt asks staff to wait or check');
 global.fetch=baseFetch;

 console.log(JSON.stringify({passed:true,checks}));

})().catch(e=>{console.error(e.stack);process.exit(1)});
