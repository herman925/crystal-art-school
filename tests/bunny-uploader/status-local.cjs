const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

// Exercise the actual editor component with the existing REST response shapes.
let component, interval, tree, cursor = 0, states = [], refs = [], calls = [], replies = [];
const stored = new Map([['cas-bunny-pending:1:2:3', JSON.stringify({id:'job',name:'private.mp4',size:12,modified:1})]]);
const input = {value:'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa:0'};
const wp = {element:{
  createElement:(type, props, ...children)=>({type, props:props||{}, children}),
  useState(initial){const i=cursor++; if (!(i in states)) states[i]=initial; return [states[i], v=>{states[i]=typeof v==='function'?v(states[i]):v;}];},
  useRef(initial){const i=cursor++; return refs[i]||(refs[i]={current:initial});},
  useEffect(fn){if(!interval)fn();}
}};
const lesson={registerField(){},registerContent(slot,v){component=v.component;}};
const basic={registerField(){},registerContent(){}};
const localStorage={get length(){return stored.size;},key:i=>Array.from(stored.keys())[i],getItem:k=>stored.get(k)||null,removeItem:k=>stored.delete(k)};
const context={wp,window:{casBunnyEditor:{root:'/',nonce:'test',user:1,course:2},Tutor:{CourseBuilder:{Curriculum:{Lesson:lesson},Basic:basic}}},localStorage,
 document:{querySelector:()=>input},setInterval:fn=>{interval=fn;return 1;},clearInterval(){},setTimeout:()=>1,clearTimeout(){},Date,console,
 fetch:async(path,opts)=>{calls.push([path,opts.method]);const reply=replies.shift();assert.ok(reply,'unexpected request '+path);return {ok:reply.ok!==false,json:async()=>reply.body};}};
context.Tutor=context.window.Tutor;
vm.runInNewContext(fs.readFileSync('wp-content/plugins/cas-bunny-uploader/assets/editor.js','utf8'),context);
function render(){cursor=0;tree=component.type({});return tree;}
function find(node,predicate){if(!node||typeof node!=='object')return null;if(predicate(node))return node;for(const child of node.children||[]){const result=find(child,predicate);if(result)return result;}return null;}
function status(){return find(tree,n=>n.props.role==='status').children.join('');}
async function flush(){for(let i=0;i<30;i++)await Promise.resolve();render();}
async function check(reply){replies.push(reply);find(tree,n=>n.type==='button'&&n.children[0]==='Check status').props.onClick();await flush();}
(async()=>{
 render();replies.push({body:{lesson:3,pending:{id:'job',state:'uploading'},revision:0}});interval();await flush();
 await check({ok:false,body:{message:'SECRET provider URL'}});assert.match(status(),/could not be confirmed.*Check status again/);assert.doesNotMatch(status(),/SECRET|expired|quota/i);assert.equal(stored.size,1);
 await check({body:{id:'job',state:'uploading',progress:0}});assert.match(status(),/Transfer not confirmed as complete.*resume.*Last checked/);
 await check({body:{id:'job',state:'processing',progress:42}});assert.match(status(),/Processing.*42%.*Check status again later/);
 await check({body:{id:'job',state:'processing',progress:0}});assert.doesNotMatch(status(),/0%/);
 await check({body:{id:'job',state:'unknown',progress:0}});assert.match(status(),/could not be confirmed.*Check again/);
 await check({body:{id:'job',state:'failed',progress:0}});assert.match(status(),/processing failed.*MP4 \(H\.264\/AAC\).*administrator/);
 assert.deepEqual(calls.map(x=>x[1]),Array(calls.length).fill('GET'));assert.equal(stored.size,0,'U3: failed job clears stale localStorage pending entry');
 stored.set('cas-bunny-pending:1:2:3', JSON.stringify({id:'job',name:'private.mp4',size:12,modified:1}));
 await check({body:{id:'job',state:'cancelled',progress:0}});assert.equal(stored.size,0,'U3: cancelled job clears stale localStorage pending entry');
 stored.set('cas-bunny-pending:1:2:3', JSON.stringify({id:'job',name:'private.mp4',size:12,modified:1}));
 replies.push({body:{id:'job',state:'ready',progress:100}},{body:{revision:1}});
 // The native bridge needs a real input setter; model its normal behaviour.
 context.HTMLInputElement=function(){};Object.defineProperty(context.HTMLInputElement.prototype,'value',{set(v){this.valueSet=v;}});input.dispatchEvent=()=>{};context.Event=function(){};
 find(tree,n=>n.type==='button'&&n.children[0]==='Check status').props.onClick();await flush();
 // Reopening an unfinished upload now requires a deliberate choice before attaching it.
 assert.match(status(),/finished processing this upload.*Use this upload/);assert.equal(calls.filter(x=>x[1]==='POST').length,0);assert.equal(stored.size,0);
 find(tree,n=>n.type==='button'&&n.children[0]==='Use this upload').props.onClick();await flush();
 assert.equal(status(),'Ready — click Update (top right) to save this video to the lesson.');assert.equal(stored.size,0);assert.equal(calls.filter(x=>x[1]==='POST').length,1);assert.match(calls.at(-1)[0],/\/selection$/);
 console.log('Status response, failed retry, privacy, and deliberate recovery selection flow passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
