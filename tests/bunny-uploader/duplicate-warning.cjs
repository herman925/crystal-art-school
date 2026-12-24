// Offline component test with synthetic REST responses; no provider or WordPress access.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/assets/editor.js', 'utf8');
const settle = () => new Promise(r => setImmediate(r));
async function scenario(options = {}) {
 let slots=[], cursor=0, lesson, highlight, tree, creates=0, selections=0, resolveList, resolveSelection, resolveStatus, selectionFails=!!options.selectionFails, interval, timers=[];
 const input={value:'', dispatchEvent(){}};
 const file={name:'different.mp4',size:100,lastModified:1};
 const store=new Map(Object.entries(options.store || {}));
 class Input {} Object.defineProperty(Input.prototype,'value',{set(v){input.value=v;}});
 const hooks={createElement(type,props,...children){return {type,props:props||{},children};},useRef(v){let i=cursor++;return slots[i]||(slots[i]={current:v});},useState(v){let i=cursor++;if(!(i in slots))slots[i]=v;return [slots[i],v=>{slots[i]=typeof v==='function'?v(slots[i]):v;}];},useEffect(fn){if(!interval)fn();}};
 const calls=[];
 const env={wp:{element:hooks},window:{casBunnyEditor:{root:'/',course:1,user:1,nonce:'x'}},document:{querySelector(q){return q.includes('title')?{value:'Lesson A'}:input;}},HTMLInputElement:Input,Event:class {},crypto:{getRandomValues(a){a.fill(1)}},Uint8Array,localStorage:{get length(){return store.size},key(i){return [...store.keys()][i]},getItem(k){return store.get(k)||null},setItem(k,v){store.set(k,v)},removeItem(k){store.delete(k)}},setTimeout(fn){timers.push(fn);return timers.length},clearTimeout(){},setInterval(fn){interval=fn;return 1},clearInterval(){},console,fetch:async(url,opt)=>{calls.push({url,body:opt.body&&JSON.parse(opt.body)});if(url.includes('library?')){if(options.listFail)throw Error('offline');if(options.delayList)return new Promise(r=>{resolveList=r});return {ok:true,json:async()=>options.rows||[]};}if(url.endsWith('/contexts/'+ 'a'.repeat(32)))return {ok:true,json:async()=>({revision:0,pending:{id:'b'.repeat(32),state:'processing'}})};if(url.endsWith('/contexts'))return {ok:true,json:async()=>({id:'a'.repeat(32),revision:0,current:{has_video:true}})};if(url.endsWith('/selection')){selections++;if(selectionFails){selectionFails=false;throw Error('selection failed');}if(options.delaySelection)return new Promise(r=>{resolveSelection=r});return {ok:true,json:async()=>({revision:1})};}if(url.endsWith('/uploads')){creates++;return {ok:true,json:async()=>({id:'b'.repeat(32),state:'creating'})};}if(url.includes('/uploads/')){if(options.delayStatus)return new Promise(r=>{resolveStatus=r});return {ok:true,json:async()=>({id:'b'.repeat(32),state:'failed'})};}throw Error('unexpected '+url);},tus:{Upload:class {}},Tutor:{CourseBuilder:{Curriculum:{Lesson:{registerField(){},registerContent(slot,o){lesson=o.component.type;}}},Basic:{registerField(){},registerContent(slot,o){highlight=o.component.type;}}}}};env.window.Tutor=env.Tutor;vm.runInNewContext(source,env);
 function render(){cursor=0;tree=(options.highlight?highlight:lesson)({courseMode:!!options.highlight});return tree;}
 function all(node){if(Array.isArray(node))return node.flatMap(all);if(!node||typeof node!=='object')return [];return [node,...(node.children||[]).flatMap(all)];}
 function button(text){return all(tree).find(x=>x.type==='button'&&x.children.some(c=>typeof c==='string'&&(text==='Cancel'?c===text:c.includes(text))));}
 function text(){return all(tree).flatMap(x=>x.children||[]).filter(x=>typeof x==='string').join(' ');}
 function choose(resume=false){all(tree).find(x=>x.type==='input'&&x.props.type==='file').props.onChange({target:{files:[file],dataset:{resume:resume?'yes':''},value:'x'}});}
 async function tick(){await settle();await settle();render();}
 render();if(options.pending){input.value='a'.repeat(32)+':0'; interval(); await tick();button('Check status').props.onClick();}if(options.highlight){const checkbox=all(tree).find(x=>x.type==='input'&&x.props.type==='checkbox');checkbox.props.onChange({target:{checked:true}});render();}if(!options.noChoose)choose(!!options.resume);await tick();
 return {render,button,find:p=>all(tree).find(p),text,tick,calls,input,watch:()=>interval(),choose,runTimers:()=>{let t=timers;timers=[];t.forEach(fn=>fn());},resolveStatus:()=>resolveStatus({ok:true,json:async()=>({id:'b'.repeat(32),state:'ready'})}),get creates(){return creates},get selections(){return selections},resolveList:()=>resolveList({ok:true,json:async()=>[{id:'1',title:'Lesson A'}]}),resolveSelection:()=>resolveSelection({ok:true,json:async()=>({revision:1})})};
}
(async()=>{
 const match=[{id:'1',title:'Lesson A',duration:10}];
 let a=await scenario({rows:match});assert.match(a.text(),/Possible match/);a.button('Cancel').props.onClick();a.render();assert.equal(a.creates,0);assert.equal(a.selections,0);assert.match(a.text(),/current selection is unchanged/);
 let b=await scenario({rows:[...match,{id:'2',title:'Lesson A',duration:10}]});assert.match(b.text(),/cannot be reliably distinguished/);assert(!b.button('Use existing'));
 let c=await scenario({rows:match});let upload=c.button('Upload as new'),reuse=c.button('Use existing');upload.props.onClick();upload.props.onClick();reuse.props.onClick();await c.tick();assert.equal(c.creates,1);assert.equal(c.selections,0);
 let d=await scenario({rows:match,delaySelection:true});upload=d.button('Upload as new');reuse=d.button('Use existing');reuse.props.onClick();reuse.props.onClick();upload.props.onClick();await d.tick();assert.equal(d.selections,1);assert.equal(d.creates,0);d.resolveSelection();await d.tick();assert.equal(d.creates,0);
 let e=await scenario({rows:match,selectionFails:true});e.button('Use existing').props.onClick();await e.tick();assert.match(e.text(),/selection failed/);e.button('Use existing').props.onClick();await e.tick();assert.equal(e.selections,2);assert.equal(e.creates,0);
 let f=await scenario({rows:[]});assert(!f.button('Upload as new'),'0 matches must not pause for Upload as new');assert.equal(f.creates,1,'0 matches must start upload immediately');f.button('Show upload log')&&f.button('Show upload log').props.onClick();f.render();assert.match(f.text(),/Duplicate check: 0 matches — starting upload/);
 let g=await scenario({listFail:true});assert.match(g.text(),/does not mean there is no duplicate/);assert.equal(g.creates,0);
 let h=await scenario({delayList:true});h.button('Cancel check').props.onClick();h.resolveList();await h.tick();assert(!h.button('Upload as new'));assert.equal(h.creates,0);
 let i=await scenario({delayList:true});i.input.value='c'.repeat(32)+':0';i.resolveList();await i.tick();assert(!i.button('Upload as new'));assert.equal(i.creates,0);
 let j=await scenario({rows:match});const stale=j.button('Upload as new');j.input.value='c'.repeat(32)+':0';stale.props.onClick();await j.tick();assert.equal(j.creates,0);
 const stored=JSON.stringify({id:'b'.repeat(32),name:'different.mp4',size:100,modified:1});let k=await scenario({resume:true,store:{'cas-bunny-pending:1:1:0':stored}});assert(k.calls.some(x=>x.url.endsWith('/uploads/'+ 'b'.repeat(32))));assert(!k.calls.some(x=>x.url.includes('library?')));assert.equal(k.creates,0);
 let l=await scenario({highlight:true});assert(!l.calls.some(x=>x.url.includes('library?')));assert.equal(l.creates,1);
 for(const action of ['Cancel','Use existing','Upload as new']){let r=await scenario({pending:true,rows:match,delayStatus:true});r.runTimers();(action==='Cancel'?r.button('Cancel check')||r.button('Cancel'):r.button(action)).props.onClick();r.resolveStatus();await r.tick();assert.equal(r.selections,action==='Use existing'?1:0,action+' must not select old upload');if(action==='Cancel'){r.runTimers();assert(r.calls.filter(x=>x.url.endsWith('/uploads/'+ 'b'.repeat(32))).length>=2,'cancel resumes status polling');}}
 // A status response queued before a picker choice must not overwrite that deliberate choice.
 let m=await scenario({pending:true,rows:match,delayStatus:true,noChoose:true});
 m.button('Choose existing').props.onClick();await m.tick();
 m.find(x=>x.type==='button'&&x.children.some(c=>typeof c==='string'&&c.startsWith('Lesson A ·'))).props.onClick();await m.tick();
 assert.equal(m.selections,1);m.resolveStatus();await m.tick();assert.equal(m.selections,1,'queued status must not select again after a picker choice');
 console.log('PASS: duplicate warning synthetic component checks (race, cancellation, ambiguity, failure, resume, highlights)');
})().catch(e=>{console.error(e);process.exitCode=1});
