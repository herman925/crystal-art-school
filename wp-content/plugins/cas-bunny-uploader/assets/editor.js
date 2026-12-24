/* Uses Tutor's supported content/field slots; the named-input bridge is tested against the native save payload. */
(function () {
 'use strict';
 var el=wp.element.createElement, useState=wp.element.useState, useEffect=wp.element.useEffect, useRef=wp.element.useRef;
 var cfg=window.casBunnyEditor;
 var SESSION_EXPIRED='Your session expired or changed. Copy any unsaved changes, reload this page, and try again.';
 var CHUNK_SIZE=8*1024*1024;
 var RETRY_DELAYS=[0,1000,3000,5000,10000];
 var SIGNATURE_REFRESH_BUFFER=15*60;
 var MAX_LOG_ENTRIES=150;
 function isSessionError(e){return !!(e&&(e.status===401||e.status===403||e.code==='rest_cookie_invalid_nonce'||e.code==='cas_video_forbidden'));}
 function errorMessage(e,fallback){if(isSessionError(e))return SESSION_EXPIRED;return (e&&e.message)||fallback||'The video operation could not be verified.';}
 function formatBytes(n){
  if(typeof n!=='number'||!isFinite(n)||n<0)return '0 B';
  if(n<1024)return Math.round(n)+' B';
  if(n<1024*1024)return (n/1024).toFixed(1)+' KB';
  if(n<1024*1024*1024)return (n/(1024*1024)).toFixed(1)+' MB';
  return (n/(1024*1024*1024)).toFixed(2)+' GB';
 }
 function formatTime(d){
  var dt=d instanceof Date?d:new Date();
  return String(dt.getHours()).padStart(2,'0')+':'+String(dt.getMinutes()).padStart(2,'0')+':'+String(dt.getSeconds()).padStart(2,'0');
 }
 function sanitizeText(value,secrets,maxLen){
  var out=String(value==null?'':value);
  if(cfg&&typeof cfg.nonce==='string'&&cfg.nonce.length>=8)out=out.split(cfg.nonce).join('[REDACTED]');
  if(secrets&&secrets.length){
   for(var i=0;i<secrets.length;i++){
    var sec=secrets[i];
    if(typeof sec==='string'&&sec.length>=6)out=out.split(sec).join('[REDACTED]');
   }
  }
  out=out.replace(/\b(AuthorizationSignature|AccessKey|X-WP-Nonce|Authorization|Cookie|Set-Cookie|Api-?Key)\b(["']?\s*[:=]\s*)(?:"[^"]*"|'[^']*'|[^\s,;'"&})\]]+)/gi,'$1$2[REDACTED]');
  out=out.replace(/\bwordpress_(?:logged_in|sec)_[A-Za-z0-9_]+=[^\s,;'"&})\]]+/gi,'[REDACTED]');
  out=out.replace(/\bBearer\s+[A-Za-z0-9._~+/=-]+/gi,'Bearer [REDACTED]');
  out=out.replace(/([?&](?:token|access_key|apikey|api_key|signature|nonce|_wpnonce)=)[^&\s'")\]]+/gi,'$1[REDACTED]');
  out=out.replace(/\b[a-f0-9]{64}\b/gi,'[REDACTED]');
  out=out.replace(/\s+/g,' ').trim();
  var limit=maxLen||240;
  if(out.length>limit)out=out.slice(0,limit-1)+'…';
  return out;
 }
 function formatApiError(e,secrets){
  if(isSessionError(e)){
   var sCode=e&&e.status?'HTTP '+e.status:'HTTP 403';
   var wCode=e&&e.code?' ('+sanitizeText(e.code,secrets,60)+')':'';
   return sCode+wCode+': Session expired or nonce invalid — reload required';
  }
  var prefix=e&&e.status?'HTTP '+e.status:'Network error';
  var code=e&&e.code?' ('+sanitizeText(e.code,secrets,60)+')':'';
  var msg=e&&e.message?': '+sanitizeText(e.message,secrets,180):'';
  return prefix+code+msg;
 }
 function extractTusError(err,secrets){
  var res=err&&err.originalResponse;
  var status=0,body='';
  if(res){
   try{status=typeof res.getStatus==='function'?Number(res.getStatus())||0:(Number(res.status)||0);}catch(e){}
   try{body=typeof res.getBody==='function'?String(res.getBody()||''):String(res.body||'');}catch(e){}
  }
  var causing=err&&err.causingError;
  var rawMsg=err&&err.message?String(err.message):'';
  var cleanBody=sanitizeText(body,secrets,200);
  var cleanMsg=sanitizeText(rawMsg,secrets,200);
  var cleanCausing=causing&&causing.message?sanitizeText(causing.message,secrets,160):'';
  var detail=cleanBody||cleanMsg||cleanCausing||'Transfer interrupted';
  return {status:status,body:cleanBody,message:cleanMsg,detail:detail,causing:causing};
 }
 function api(path,body){return fetch(cfg.root+path,{method:body===undefined?'GET':'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-WP-Nonce':cfg.nonce},body:body===undefined?undefined:JSON.stringify(body)}).then(async function(r){var d=null;try{d=await r.json();}catch(e){d=null;}if(!r.ok){var err=new Error((d&&d.message)||'The video operation could not be verified.');err.status=r.status||0;err.code=(d&&d.code)||'';throw err;}if(d===null){var bad=new Error('The video operation could not be verified.');bad.status=r.status||0;bad.code='';throw bad;}return d;});}
 function input(field){return document.querySelector('input[name="'+field+'"]');}
 function bridge(value,field){var node=input(field);if(!node)throw new Error('Reopen the editor before selecting its video.');Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(node,value);node.dispatchEvent(new Event('input',{bubbles:true}));node.dispatchEvent(new Event('change',{bubbles:true}));}
 function duration(n){return Math.floor(n/60)+':'+String(n%60).padStart(2,'0');}
 function random(){var a=new Uint8Array(16);crypto.getRandomValues(a);return Array.from(a,function(n){return n.toString(16).padStart(2,'0');}).join('');}
 function Video(props){
  var courseMode=!!(props&&props.courseMode),target=courseMode?'course':'lesson',field=courseMode?'_cas_bunny_course_edit':'_cas_bunny_edit',destination=courseMode?'course':'lesson';
  var ctx=useRef(null),active=useRef(null),currentRef=useRef(null),upload=useRef(null),timer=useRef(null),fileInput=useRef(null),alive=useRef(true),last=useRef(''),generation=useRef(0),decision=useRef(null),autoUse=useRef(true),receiptFailed=useRef(false);
  var secretsRef=useRef([]),logRef=useRef([]),logSeq=useRef(0),logBoxRef=useRef(null),selectedFileRef=useRef(null),lastProgressRef=useRef(null),lastPollKeyRef=useRef(''),copyTimer=useRef(null);
  var publicState=useState(false),publicApproved=publicState[0],setPublicApproved=publicState[1],publicRef=useRef(false);
  var logState=useState([]),logEntries=logState[0],setLogEntries=logState[1];
  var logOpenState=useState(false),logOpen=logOpenState[0],setLogOpen=logOpenState[1];
  var copyState=useState(''),copyStatus=copyState[0],setCopyStatus=copyState[1];
  var state=useState({message:'Choose a film for this '+destination+'.',busy:false,current:null,candidate:null,staged:'',recoverable:null,received:false,library:null,error:'',progress:null,contextLoaded:false}),s=state[0],set=state[1];
  function update(v){if(alive.current)set(function(old){return Object.assign({},old,v);});}
  function trackSecret(val){if(typeof val==='string'&&val.length>=6&&secretsRef.current.indexOf(val)<0)secretsRef.current.push(val);}
  function addLog(text,level){
   var clean=sanitizeText(text,secretsRef.current,300);
   var entry={id:++logSeq.current,time:formatTime(new Date()),text:clean,level:level||'info'};
   var next=logRef.current.concat([entry]);
   if(next.length>MAX_LOG_ENTRIES)next=next.slice(next.length-MAX_LOG_ENTRIES);
   logRef.current=next;
   if(alive.current){
    setLogEntries(next);
    if(level==='error')setLogOpen(true);
   }
  }
  function setProgress(phase,stage,percent,detail,indeterminate){
   var pct=typeof percent==='number'&&isFinite(percent)?Math.max(0,Math.min(100,Math.round(percent))):0;
   var next={phase:phase,stage:stage,percent:pct,detail:detail||'',indeterminate:!!indeterminate};
   lastProgressRef.current=next;
   return next;
  }
  function buildCopyText(){
   var lines=['=== CAS Bunny Uploader Log ===','Timestamp: '+new Date().toISOString(),'Target: '+target,'Course ID: '+(cfg&&cfg.course!=null?cfg.course:'unknown')];
   if(!courseMode)lines.push('Lesson ID: '+(ctx.current&&ctx.current.lesson?ctx.current.lesson:'new'));
   if(selectedFileRef.current){
    var f=selectedFileRef.current;
    lines.push('File: '+f.name+' ('+formatBytes(f.size)+', '+f.size+' bytes, '+(f.type||'unknown')+')');
   }
   lines.push('User-Agent: '+(typeof navigator!=='undefined'&&navigator.userAgent?navigator.userAgent:'unknown'));
   lines.push('---');
   for(var i=0;i<logRef.current.length;i++){
    var item=logRef.current[i];
    lines.push('['+item.time+'] '+item.text);
   }
   return lines.map(function(line){return sanitizeText(line,secretsRef.current,400);}).join('\n');
  }
  function showCopyFeedback(label){
   clearTimeout(copyTimer.current);
   if(alive.current)setCopyStatus(label);
   copyTimer.current=setTimeout(function(){if(alive.current)setCopyStatus('');},2000);
  }
  function fallbackCopy(text){
   try{
    if(typeof document==='undefined'||typeof document.createElement!=='function'||!document.body)return false;
    var ta=document.createElement('textarea');
    ta.value=text;
    ta.setAttribute('readonly','');
    ta.style.position='fixed';
    ta.style.opacity='0';
    document.body.appendChild(ta);
    ta.select();
    var ok=typeof document.execCommand==='function'&&document.execCommand('copy');
    document.body.removeChild(ta);
    return !!ok;
   }catch(e){return false;}
  }
  function copyLog(){
   var text=buildCopyText();
   if(typeof navigator!=='undefined'&&navigator.clipboard&&typeof navigator.clipboard.writeText==='function'){
    navigator.clipboard.writeText(text).then(function(){showCopyFeedback('Copied');}).catch(function(){showCopyFeedback(fallbackCopy(text)?'Copied':'Copy failed');});
    return;
   }
   showCopyFeedback(fallbackCopy(text)?'Copied':'Copy failed');
  }
  function title(){var n=document.querySelector(courseMode?'input[name="post_title"]':'input[name="title"]');return n?n.value.trim():'';}
  function pending(id){for(var i=0;i<localStorage.length;i++){var k=localStorage.key(i);if(k.indexOf('cas-bunny-pending:'+cfg.user+':'+cfg.course+':')!==0)continue;try{var v=JSON.parse(localStorage.getItem(k));if(v&&v.id===id)return {key:k,value:v};}catch(e){}}return null;}
  function key(){return 'cas-bunny-pending:'+cfg.user+':'+cfg.course+':'+(courseMode?'highlight':ctx.current&&ctx.current.lesson||0);}
  function hasStoredPending(){try{var raw=localStorage.getItem(key());if(!raw)return false;var v=JSON.parse(raw);return !!(v&&v.id);}catch(e){return false;}}
  function jobResumable(j){return !!(j&&(j.state==='uploading'||(j.state==='processing'&&!j.received)));}
  function readyMessage(){return courseMode?'Ready — click Update (top right) to save this highlights video.':'Ready — click Update (top right) to save this video to the lesson.';}
  function unsavedBannerText(){if(s.staged==='remove')return courseMode?'Not saved yet — click Update (top right) to remove this highlights video.':'Not saved yet — click Update (top right) to remove this video.';return courseMode?'Not saved yet — click Update (top right) to save this highlights video.':'Not saved yet — click Update (top right) to save this video.';}
  async function context(){if(ctx.current)return ctx.current;var g=generation.current,data=await api('contexts',{course:cfg.course,lesson:0,target:target});if(!stillHere(g))return null;ctx.current={id:data.id,revision:data.revision,lesson:0};currentRef.current=data.current||null;update({current:data.current});return ctx.current;}
  function stillHere(g){var n=input(field),id=n&&n.value&&n.value.split(':')[0];return alive.current&&g===generation.current&&(!id||!ctx.current||id===ctx.current.id);}
  async function select(which,job){if(courseMode&&which==='use'&&!publicRef.current)throw new Error('Confirm the film is approved for the public course preview.');var g=generation.current,c=await context();if(!stillHere(g))return;var d=await api('contexts/'+c.id+'/selection',{selection:which,video:job?job.id:'',public_preview:courseMode&&publicRef.current});if(!stillHere(g))return;if(courseMode&&which!=='use'){publicRef.current=false;setPublicApproved(false);}c.revision=d.revision;last.current=c.id+':'+d.revision;bridge(last.current,field);var hasSaved=!!(currentRef.current&&currentRef.current.has_video);update({candidate:which==='use'?job:null,staged:which==='use'?'use':which==='remove'?'remove':'',library:null,error:'',message:which==='use'?readyMessage():which==='remove'?'The film will be removed from this '+destination+' when you save.':hasSaved?'Change cancelled. The saved film is unchanged.':'Selection cleared. Choose a film for this '+destination+'.'});}
  var UNCONFIRMED='The transfer handoff could not be confirmed. Keep this page open and check status before leaving.';
  function leaving(){return ' Your transfer is recorded as received and you can leave this page. Reopen this lesson and choose “Use this upload” once Bunny has finished processing.';}
  function confirmed(){if(!active.current||!active.current.id)return Promise.resolve(false);return api('uploads/'+active.current.id+'/received',{}).then(function(j){active.current=j;receiptFailed.current=!j.received;if(j.received)addLog('Server confirmed Bunny received file.');else addLog('Receipt confirmation returned unconfirmed.','warn');update({received:!!j.received,error:j.received?'':UNCONFIRMED});return !!j.received;}).catch(function(e){receiptFailed.current=true;addLog('Receipt confirmation failed: '+formatApiError(e,secretsRef.current),'error');update({received:false,error:isSessionError(e)?SESSION_EXPIRED:UNCONFIRMED});return false;});}
  async function poll(id,manual){
   if(decision.current)return;var g=generation.current;clearTimeout(timer.current);
   if(manual)addLog('Checking Bunny status for job '+String(id).slice(0,8)+'…');
   try{var j=await api('uploads/'+id);if(!stillHere(g)||decision.current)return;active.current=j;var checked=' Last checked: '+new Date().toLocaleTimeString()+'.';
    var pollKey=j.state+':'+(typeof j.progress==='number'?j.progress:'')+':'+(j.duration||0);
    if(j.state==='ready'){
     var data=pending(id);if(data)localStorage.removeItem(data.key);
     if(manual||pollKey!==lastPollKeyRef.current){lastPollKeyRef.current=pollKey;addLog('Bunny status: ready'+(j.duration?' (duration '+duration(j.duration)+')':'')+'.');}
     var readyProg=setProgress('ready','Ready',100,'100%',false);
     if(!autoUse.current){update({busy:false,error:'',recoverable:j,progress:readyProg,message:'Bunny finished processing this upload. Use this upload to attach it, or choose another film.'+checked});return;}
     await select('use',j);if(!stillHere(g))return;
     update({busy:false,error:'',progress:readyProg,message:readyMessage()+checked});return;
    }
    if(j.state==='uploading'){
     if(manual||pollKey!==lastPollKeyRef.current){lastPollKeyRef.current=pollKey;addLog('Bunny status: uploading (transfer not confirmed complete).','warn');}
     var prev=lastProgressRef.current;
     update({busy:false,error:'',progress:setProgress('interrupted','Interrupted',prev?prev.percent:0,prev&&prev.detail?prev.detail:'Transfer incomplete',false),message:'Transfer not confirmed as complete. Check status again, or resume with the same file.'+checked});return;
    }
    if(['failed','cancelled','unknown'].indexOf(j.state)>=0){
     if(manual||pollKey!==lastPollKeyRef.current){lastPollKeyRef.current=pollKey;addLog('Bunny status: '+j.state+'.',j.state==='failed'?'error':'warn');}
     var termProg=j.state==='failed'?setProgress('error','Error',0,'Processing failed',false):null;
     update({busy:false,error:'',progress:termProg,message:(j.state==='failed'?'Video processing failed. Ask the administrator for help.':j.state==='cancelled'?'Upload cancelled. The saved video is unchanged.':'Status could not be confirmed. Check again or ask the administrator for help.')+checked});return;
    }
    var encPct=typeof j.progress==='number'&&j.progress>0&&j.progress<=100?Math.floor(j.progress):0;
    if(manual||pollKey!==lastPollKeyRef.current){lastPollKeyRef.current=pollKey;addLog('Bunny status: '+(j.state||'processing')+(encPct>0?' (encode '+encPct+'%)':'')+'.');}
    var procProg=setProgress('processing','Processing in Bunny…',encPct,encPct>0?encPct+'%':'Encoding…',encPct===0);
    update({error:receiptFailed.current?UNCONFIRMED:'',received:!!j.received,progress:procProg,message:(j.state==='processing'?'Processing — Bunny is preparing playback'+(encPct>0?' ('+encPct+'%)':'')+'. Check status again later.':'Status could not be confirmed. Check again.')+checked+(j.received?leaving():'')});timer.current=setTimeout(function(){if(stillHere(g)&&!decision.current)poll(id,false);},5000);
   }catch(e){
    if(!stillHere(g))return;
    if(isSessionError(e)){
     addLog('Status check failed: '+formatApiError(e,secretsRef.current),'error');
     update({busy:false,error:SESSION_EXPIRED,progress:setProgress('error','Error',0,'Session expired',false),message:'Reload this page to continue.'});return;
    }
    addLog('Status check failed: '+formatApiError(e,secretsRef.current),'warn');
    update({busy:false,error:'',message:'Status could not be confirmed. Check status again before starting another upload.'});
   }
  }
  function reuseRecoverable(){var job=s.recoverable;if(!job)return;chooseVideo('use',job).then(function(){update({recoverable:null});}).catch(function(e){addLog('Attach upload failed: '+formatApiError(e,secretsRef.current),'error');update({error:errorMessage(e)});});}
  async function checkDuplicate(file){
   if(!file)return;if(!title()){update({error:'Enter a lesson name first.'});return;}
   clearTimeout(timer.current);decision.current={checking:true};var g=++generation.current, name=title();
   selectedFileRef.current={name:file.name||'video',size:Number(file.size)||0,type:file.type||''};
   addLog('File selected: "'+(file.name||'video')+'" ('+formatBytes(file.size)+', '+(Number(file.size)||0)+' bytes, '+(file.type||'unknown')+').');
   addLog('Checking library for duplicate titles ("'+name+'")…');
   update({busy:true,checking:true,error:'',library:null,check:null,progress:setProgress('checking','Checking library…',0,formatBytes(file.size),true),message:'Checking available lesson films…'});
   try{await context();if(!stillHere(g))return;var rows=await api('library?course='+cfg.course+'&target=lesson');if(!stillHere(g))return;
    var matches=rows.filter(function(j){return (j.title||'').trim().toLocaleLowerCase()===name.toLocaleLowerCase();});
    if(title()!==name){
     decision.current=null;
     update({busy:false,checking:false,check:null,progress:null,error:'The lesson changed. Choose the file again to check.'});
     return;
    }
    if(matches.length===0){
     addLog('Duplicate check: 0 matches — starting upload');
     decision.current=null;
     update({checking:false,check:null});
     return start(file,false,true);
    }
    addLog('Duplicate check complete: '+matches.length+' match(es) in '+rows.length+' indexed film(s).');
    var check={file:file,matches:matches,name:name,unavailable:false,context:ctx.current&&ctx.current.id,locked:false};decision.current=check;update({busy:false,checking:false,check:check,progress:null,message:'Check complete. Review your choice before uploading.'});
   }catch(e){
    if(!stillHere(g))return;
    if(isSessionError(e)){
     decision.current=null;
     addLog('Duplicate check blocked: '+formatApiError(e,secretsRef.current),'error');
     update({busy:false,checking:false,check:null,progress:setProgress('error','Error',0,'Session expired',false),error:SESSION_EXPIRED,message:'Reload this page before uploading.'});return;
    }
    addLog('Duplicate check failed: '+formatApiError(e,secretsRef.current),'warn');
    var check={file:file,matches:[],name:name,unavailable:true,context:ctx.current&&ctx.current.id,locked:false};decision.current=check;update({busy:false,checking:false,check:check,progress:null,error:'The available film list could not be checked.',message:'Review your choice before uploading.'});
   }
  }
  function claim(check){
   if(!check||decision.current!==check||check.locked)return false;
   var n=input(field), token=n&&n.value&&n.value.split(':')[0];
   if((token&&token!==check.context)||title()!==check.name){decision.current=null;++generation.current;update({check:null,progress:null,error:'The lesson changed. Choose the file again to check.'});return false;}
   check.locked=true;return true;
  }
  async function reuse(check,job){
   if(!claim(check))return;stopPolling();var g=generation.current;update({busy:true,error:''});
   try{await select('use',job);if(stillHere(g)){decision.current=null;addLog('Selected existing film (job '+String(job.id).slice(0,8)+').');update({busy:false,check:null,progress:null});}}
   catch(e){if(stillHere(g)&&decision.current===check){addLog('Select existing failed: '+formatApiError(e,secretsRef.current),'error');if(isSessionError(e)){decision.current=null;update({busy:false,check:null,progress:setProgress('error','Error',0,'Session expired',false),error:SESSION_EXPIRED,message:'Reload this page to continue.'});return;}check.locked=false;update({busy:false,error:errorMessage(e)});}}
  }
  function stopPolling(){++generation.current;clearTimeout(timer.current);}
  function chooseVideo(which,job){stopPolling();return select(which,job);}
  function resumeAfterCheck(){decision.current=null;stopPolling();var j=active.current,g=generation.current;if(j&&j.state==='processing')timer.current=setTimeout(function(){if(stillHere(g)&&!decision.current)poll(j.id,false);},5000);}
  function uploadNew(check){if(!claim(check))return;decision.current=null;start(check.file,false,true);}
  async function start(file,resume,alreadyLoggedFile){
   if(!file)return;if(courseMode&&!publicRef.current){update({error:'Confirm the film is approved for the public course preview.'});return;}if(!title()){update({error:'Enter a '+destination+' name first.'});return;}
   try{
    var g=++generation.current;
    selectedFileRef.current={name:file.name||'video',size:Number(file.size)||0,type:file.type||''};
    if(!alreadyLoggedFile){
     addLog('File selected'+(resume?' (resume)':'')+': "'+(file.name||'video')+'" ('+formatBytes(file.size)+', '+(Number(file.size)||0)+' bytes, '+(file.type||'unknown')+').');
    }
    var c=await context();if(!stillHere(g))return;
    autoUse.current=true;receiptFailed.current=false;lastPollKeyRef.current='';
    update({busy:true,checking:false,error:'',candidate:null,staged:'',recoverable:null,library:null,check:null,progress:setProgress('preparing','Preparing upload…',0,formatBytes(file.size),true),message:'Preparing upload…'});
    var saved=resume&&active.current?pending(active.current.id):null;var old=resume?(saved?saved.value:JSON.parse(localStorage.getItem(key())||'null')):null;if(resume&&!old)throw new Error('No matching transfer was found in this browser. Check status or ask the administrator before starting again.');
    if(old&&(old.name!==file.name||old.size!==file.size||old.modified!==file.lastModified))throw new Error('Choose the same original file to resume.');
    var job=old?await api('uploads/'+old.id):await api('uploads',{context:c.id,title:title(),request:random()});if(!stillHere(g))return;active.current=job;
    addLog((old?'Resuming':'Upload')+' job initialized (job '+String(job.id).slice(0,8)+', state='+job.state+').');
    if(job.state==='ready'){await select('use',job);update({busy:false,progress:setProgress('ready','Ready',100,'100%',false)});return;}
    if(['unknown','failed','cancelled','creating'].indexOf(job.state)>=0)throw new Error('This upload is not available for transfer. Check its status or contact the administrator.');
    localStorage.setItem(key(),JSON.stringify({id:job.id,name:file.name,size:file.size,modified:file.lastModified}));
    var auth=await api('uploads/'+job.id+'/authorisation',{context:c.id});if(!stillHere(g))return;
    trackSecret(auth.signature);
    var authState={signature:auth.signature,expires:Number(auth.expires)||0,jobExpires:Number(job.expires)||0,lastRefreshedAt:0};
    var refreshInFlight=null;
    var sessionAborted=false;
    var lastMilestone=-1;
    var loggedStart=false;
    var initMins=authState.expires?Math.max(0,Math.round((authState.expires-Math.floor(Date.now()/1000))/60)):0;
    addLog('Authorisation ready (video …'+String(auth.video||'').slice(-8)+', chunk '+Math.round(CHUNK_SIZE/(1024*1024))+' MB, signature valid for ~'+initMins+'m).');
    async function ensureFreshSignature(){
     if(!stillHere(g)||sessionAborted){var aborted=new Error('Upload aborted.');aborted.casAborted=true;throw aborted;}
     var now=Math.floor(Date.now()/1000);
     var remaining=authState.expires-now;
     var jobHasHeadroom=!authState.jobExpires||(now<authState.jobExpires&&authState.expires<authState.jobExpires-30);
     if(authState.expires>0&&remaining<SIGNATURE_REFRESH_BUFFER&&jobHasHeadroom&&(now-authState.lastRefreshedAt>=60)){
      if(!refreshInFlight){
       addLog('Bunny upload signature expires in ~'+Math.max(0,remaining)+'s; refreshing…');
       refreshInFlight=api('uploads/'+job.id+'/authorisation',{context:c.id}).then(function(nextAuth){
        trackSecret(nextAuth.signature);
        authState.signature=nextAuth.signature;
        authState.expires=Number(nextAuth.expires)||authState.expires;
        authState.lastRefreshedAt=Math.floor(Date.now()/1000);
        var nextMins=Math.max(0,Math.round((authState.expires-authState.lastRefreshedAt)/60));
        addLog('Refreshed Bunny upload signature (valid for ~'+nextMins+'m).');
       }).catch(function(e){
        if(isSessionError(e)){
         sessionAborted=true;
         addLog('Signature refresh blocked: '+formatApiError(e,secretsRef.current),'error');
         var prev=lastProgressRef.current;
         update({busy:false,check:null,progress:setProgress('error','Error',prev?prev.percent:0,'Session expired',false),error:SESSION_EXPIRED,message:'Reload this page before uploading.'});
         if(upload.current){try{upload.current.abort(false);}catch(_err){}}
         throw e;
        }
        addLog('Signature refresh failed: '+formatApiError(e,secretsRef.current),'warn');
        if(remaining<=30)throw e;
       }).finally(function(){refreshInFlight=null;});
      }
      await refreshInFlight;
     }
    }
    upload.current=new tus.Upload(file,{endpoint:auth.endpoint,chunkSize:CHUNK_SIZE,retryDelays:RETRY_DELAYS,removeFingerprintOnSuccess:true,
     fingerprint:function(){return Promise.resolve('cas-bunny:'+job.id+':'+file.size+':'+file.lastModified);},
     headers:{LibraryId:auth.library,VideoId:auth.video},metadata:{filetype:file.type||'application/octet-stream',title:title()},
     onBeforeRequest:async function(req){
      await ensureFreshSignature();
      if(!stillHere(g)||sessionAborted){var aborted=new Error('Upload aborted.');aborted.casAborted=true;throw aborted;}
      if(req&&typeof req.setHeader==='function'){
       req.setHeader('AuthorizationSignature',authState.signature);
       req.setHeader('AuthorizationExpire',String(authState.expires));
      }
     },
     onShouldRetry:function(err,retryAttempt,options){
      if(g!==generation.current||sessionAborted)return false;
      if(err&&err.causingError&&(isSessionError(err.causingError)||err.causingError.casAborted))return false;
      var info=extractTusError(err,secretsRef.current);
      var is4xx=info.status>=400&&info.status<500;
      var online=typeof navigator==='undefined'||navigator.onLine!==false;
      var should=(!is4xx||info.status===409||info.status===423)&&online;
      var delays=(options&&options.retryDelays)||RETRY_DELAYS;
      var delay=typeof delays[retryAttempt]==='number'?delays[retryAttempt]:0;
      if(should){
       addLog('TUS retry #'+(retryAttempt+1)+' in '+delay+'ms ('+(info.status?'HTTP '+info.status:'network error')+(info.detail?': '+info.detail:'')+').','warn');
      }else{
       addLog('TUS error not retryable ('+(info.status?'HTTP '+info.status:'error')+(info.detail?': '+info.detail:'')+').','warn');
      }
      return should;
     },
     onProgress:function(done,total){
      if(g!==generation.current)return;
      var pct=total>0?Math.min(100,Math.floor(done/total*100)):0;
      var detail=total>0?formatBytes(done)+' / '+formatBytes(total)+' ('+pct+'%)':pct+'%';
      if(!loggedStart&&done>0){
       loggedStart=true;
       if(pct>=10){
        lastMilestone=Math.floor(pct/10)*10;
        addLog('Upload progress: '+pct+'% ('+formatBytes(done)+' / '+formatBytes(total)+').');
       }
      }else if(pct>=10&&Math.floor(pct/10)*10>lastMilestone){
       lastMilestone=Math.floor(pct/10)*10;
       addLog('Upload progress: '+pct+'% ('+formatBytes(done)+' / '+formatBytes(total)+').');
      }
      update({progress:setProgress('uploading','Uploading to Bunny…',pct,detail,false),message:'Uploading — '+pct+'%. Keep this tab open.'});
     },
     onError:function(err){
      if(g!==generation.current)return;
      var prev=lastProgressRef.current;
      if(sessionAborted||(err&&err.causingError&&isSessionError(err.causingError))){
       update({busy:false,check:null,progress:setProgress('error','Error',prev?prev.percent:0,'Session expired',false),error:SESSION_EXPIRED,message:'Reload this page before uploading.'});
       return;
      }
      var info=extractTusError(err,secretsRef.current);
      addLog('TUS error ('+(info.status?'HTTP '+info.status:'network/transport')+'): '+info.detail,'error');
      if(info.status===401||info.status===403){
       update({busy:false,progress:setProgress('error','Error',prev?prev.percent:0,'HTTP '+info.status,false),message:'Upload authorisation expired or was rejected (HTTP '+info.status+').',error:'Bunny rejected the upload signature (HTTP '+info.status+'). Choose the same file with Resume upload to refresh authorisation, or reload this page if your session expired. The saved video is unchanged.'});
       return;
      }
      if(info.status>=400){
       update({busy:false,progress:setProgress('error','Error',prev?prev.percent:0,'HTTP '+info.status,false),message:'Upload failed (HTTP '+info.status+').',error:'The transfer stopped (HTTP '+info.status+(info.detail?': '+info.detail:'')+'). Choose the same file with Resume upload, or check status. The saved video is unchanged.'});
       return;
      }
      update({busy:false,progress:setProgress('interrupted','Interrupted',prev?prev.percent:0,prev&&prev.detail?prev.detail:'Connection interrupted',false),message:'Connection interrupted.',error:'The transfer stopped. Choose the same file with Resume upload, or check status. The saved video is unchanged.'});
     },
     onSuccess:function(){
      if(g!==generation.current)return;
      addLog('TUS upload complete ('+formatBytes(file.size)+'); confirming receipt with server…');
      update({busy:false,progress:setProgress('processing','Processing in Bunny…',0,'Confirming handoff…',true),message:'File transfer finished. Confirming Bunny received the whole file…'});
      confirmed().then(function(ok){if(!stillHere(g))return;if(ok)update({busy:false,received:true,error:'',message:'Bunny received the whole file. Processing continues on Bunny’s side.'+leaving()});else if(!s.error)update({busy:false,message:'Processing continues on Bunny’s side. Leave only after the handoff is confirmed — check status.'});if(active.current)poll(active.current.id,false);});
     }});
    var previous=await upload.current.findPreviousUploads();if(!stillHere(g))return;
    if(previous.length){addLog('Found previous TUS upload fingerprint; resuming transfer.');upload.current.resumeFromPreviousUpload(previous[0]);}
    addLog('TUS upload started ('+formatBytes(file.size)+').');
    update({progress:setProgress('uploading','Uploading to Bunny…',0,'0 B / '+formatBytes(file.size)+' (0%)',false),message:'Uploading — 0%. Keep this tab open.'});
    upload.current.start();
   }catch(e){
    addLog('Upload start failed: '+formatApiError(e,secretsRef.current),'error');
    if(isSessionError(e))update({busy:false,checking:false,check:null,progress:setProgress('error','Error',0,'Session expired',false),error:SESSION_EXPIRED,message:'Reload this page before uploading.'});
    else update({busy:false,checking:false,progress:setProgress('error','Error',0,'Failed',false),error:errorMessage(e)});
   }
  }
  async function cancel(){try{++generation.current;if(upload.current)await upload.current.abort(false);clearTimeout(timer.current);if(active.current)await api('uploads/'+active.current.id+'/cancel',{});var stored=active.current&&pending(active.current.id);if(stored)localStorage.removeItem(stored.key);active.current=null;lastProgressRef.current=null;addLog('Upload cancelled.');update({busy:false,candidate:null,staged:'',error:'',progress:null,message:'Upload cancelled. The saved video is unchanged.'});}catch(e){addLog('Cancel failed: '+formatApiError(e,secretsRef.current),'error');update({busy:false,error:errorMessage(e)});}}
  async function library(){try{var g=generation.current;await context();if(!stillHere(g))return;var rows=await api('library?course='+cfg.course+'&target='+target);if(!stillHere(g))return;update({library:rows,error:''});}catch(e){addLog('Library load failed: '+formatApiError(e,secretsRef.current),'error');if(isSessionError(e))update({library:null,error:SESSION_EXPIRED});else update({error:errorMessage(e)});}}
  useEffect(function(){
   alive.current=true;var loading='';
   var watch=setInterval(function(){var n=input(field);if(!n||!n.value)return;var a=n.value.split(':');if(!/^[a-f0-9]{32}$/.test(a[0]))return;
    if(!ctx.current||ctx.current.id!==a[0]){
     if(loading===a[0])return;++generation.current;decision.current=null;active.current=null;currentRef.current=null;lastProgressRef.current=null;update({busy:false,checking:false,check:null,candidate:null,staged:'',progress:null,contextLoaded:false});loading=a[0];var id=a[0],revision=Number(a[1]||0);if(courseMode&&ctx.current){publicRef.current=false;setPublicApproved(false);}ctx.current={id:id,revision:Number(a[1]||0),lesson:0};last.current=n.value;
     api('contexts/'+id).then(function(d){if(!alive.current||!ctx.current||ctx.current.id!==id)return;ctx.current.lesson=d.lesson||0;currentRef.current=d.current||null;active.current=d.pending||null;autoUse.current=false;var chosen=revision>0&&revision===d.revision?d.candidate:null;var staged=chosen?'use':(revision>0&&revision===d.revision&&d.selection==='remove'?'remove':'');if(courseMode&&chosen){publicRef.current=true;setPublicApproved(true);}update({current:d.current,candidate:chosen||null,staged:staged,recoverable:!d.pending&&!chosen&&d.recoverable?d.recoverable:null,contextLoaded:true,message:chosen?readyMessage():staged==='remove'?'The film will be removed from this '+destination+' when you save.':d.pending?'An unfinished upload was found. Check status, or resume with the same file.':d.recoverable?'A finished upload was found for this '+destination+'. It is not attached yet — use it, or choose another film.':'Choose a film for this '+destination+'.'});}).catch(function(e){addLog('Context load failed: '+formatApiError(e,secretsRef.current),'error');update({error:errorMessage(e)});});
    }else if(last.current&&n.value===ctx.current.id+':0'&&last.current!==n.value){last.current=n.value;++generation.current;decision.current=null;clearTimeout(timer.current);if(upload.current)upload.current.abort(false);lastProgressRef.current=null;update({busy:false,checking:false,check:null,candidate:null,staged:'',progress:null,message:'The saved film is unchanged. Choose a video again if needed.'});}
   },150);
   return function(){alive.current=false;++generation.current;clearInterval(watch);clearTimeout(timer.current);clearTimeout(copyTimer.current);if(upload.current)upload.current.abort(false);};
  },[]);
  useEffect(function(){
   if(logOpen&&logBoxRef.current){logBoxRef.current.scrollTop=logBoxRef.current.scrollHeight;}
  },[logEntries,logOpen]);
  var candidate=s.candidate,preview=candidate&&candidate.preview||s.current&&s.current.preview;
  var hasSavedVideo=!!(s.current&&s.current.has_video);
  var isUploading=!!(s.progress&&s.progress.phase==='uploading');
  var hasUnsavedVideo=!!(candidate||s.staged==='use'||s.staged==='remove');
  var shouldWarnUnload=isUploading||hasUnsavedVideo;
  useEffect(function(){
   if(!shouldWarnUnload||typeof window==='undefined'||typeof window.addEventListener!=='function')return;
   function onBeforeUnload(e){
    e.preventDefault();
    e.returnValue='';
    return '';
   }
   window.addEventListener('beforeunload',onBeforeUnload);
   return function(){
    if(typeof window.removeEventListener==='function')window.removeEventListener('beforeunload',onBeforeUnload);
   };
  },[shouldWarnUnload]);
  var canResume=!s.busy&&!s.checking&&!candidate&&!s.recoverable&&s.error!==SESSION_EXPIRED&&(jobResumable(active.current)||(s.progress&&s.progress.phase==='interrupted')||(!s.contextLoaded&&hasStoredPending()));
  var undoLabel=hasSavedVideo?'Cancel change':'Clear';
  return el('section',{className:'cas-bunny-uploader','aria-label':courseMode?'Course Highlights Video':'Lesson video'},
   el('h3',null,courseMode?'Course Highlights Video':'Lesson video'),el('p',null,'Videos upload directly to Bunny. Save this '+destination+' to use a ready film.'),
   courseMode?el('div',{className:'cas-bunny-public-notice'},el('strong',null,'Public preview'),el('p',null,'Visitors can watch this film without buying the course. Use a preview made for public viewing.'),el('label',{className:'cas-bunny-public-confirm'},el('input',{type:'checkbox',checked:publicApproved,disabled:s.busy||!!s.candidate,onChange:function(e){publicRef.current=e.target.checked;setPublicApproved(e.target.checked);}}),'This film is approved for the public course preview.')):null,
   preview?el('iframe',{src:preview,title:courseMode?'Public course highlight preview':'Lesson video preview',allow:'fullscreen;picture-in-picture',allowFullScreen:true,loading:'lazy'}):hasSavedVideo?el('p',null,'An existing film is saved. It will be kept unless you replace or remove it.'):null,
   candidate&&candidate.duration?el('p',null,'Video duration: '+duration(candidate.duration)):s.current&&s.current.duration?el('p',null,'Saved duration: '+duration(s.current.duration)):null,
   s.progress?el('div',{className:'cas-bunny-progress cas-bunny-progress--'+s.progress.phase},
    el('div',{className:'cas-bunny-progress-head'},
     el('span',{className:'cas-bunny-progress-stage'},s.progress.stage),
     s.progress.detail?el('span',{className:'cas-bunny-progress-meta'},s.progress.detail):null
    ),
    el('div',{className:'cas-bunny-progress-track'+(s.progress.indeterminate?' is-indeterminate':''),role:'progressbar','aria-label':s.progress.stage,'aria-valuemin':0,'aria-valuemax':100,'aria-valuenow':s.progress.percent},
     el('div',{className:'cas-bunny-progress-fill',style:{width:(s.progress.indeterminate?35:s.progress.percent)+'%'}})
    )
   ):null,
   el('p',{role:'status','aria-live':'polite'},s.message),s.error?el('p',{role:'alert',className:'cas-bunny-error'},s.error):null,
   hasUnsavedVideo?el('div',{className:'cas-bunny-unsaved-banner',role:'status','aria-live':'polite'},unsavedBannerText()):null,
   el('div',{className:'cas-bunny-actions',inert:s.check?'':undefined},el('button',{type:'button',className:'cas-bunny-btn-primary',disabled:s.busy||(courseMode&&!publicApproved),onClick:function(){fileInput.current.dataset.resume='';fileInput.current.click();}},'Upload video'),el('button',{type:'button',className:'cas-bunny-btn-link',disabled:s.busy||(courseMode&&!publicApproved),onClick:library},'Choose existing'),canResume?el('button',{type:'button',disabled:s.busy||(courseMode&&!publicApproved),onClick:function(){fileInput.current.dataset.resume='yes';fileInput.current.click();}},'Resume upload'):null,
    active.current?el('button',{type:'button',disabled:s.busy,onClick:function(){poll(active.current.id,true);}},'Check status'):null,(!s.checking&&(s.busy||active.current&&['creating','uploading','processing','failed','unknown'].indexOf(active.current.state)>=0))?el('button',{type:'button',onClick:cancel},'Cancel upload'):null,
    hasSavedVideo?el('button',{type:'button',disabled:s.busy,onClick:function(){chooseVideo('remove').catch(function(e){addLog('Remove failed: '+formatApiError(e,secretsRef.current),'error');update({error:errorMessage(e)});});}},'Remove from '+destination):null,
    (candidate||s.staged==='remove')?el('button',{type:'button',onClick:function(){chooseVideo('keep').catch(function(e){addLog(undoLabel+' failed: '+formatApiError(e,secretsRef.current),'error');update({error:errorMessage(e)});});}},undoLabel):null),
   s.checking?el('button',{type:'button',onClick:function(){resumeAfterCheck();addLog('Duplicate check cancelled.');update({busy:false,checking:false,progress:null,error:'',message:'Check cancelled. The current selection is unchanged.'});}},'Cancel check'):null,
   s.check?el('div',{className:'cas-bunny-library',role:'group','aria-label':'Review possible duplicate'},
    el('p',null,s.check.unavailable?'The title check was unavailable; this does not mean there is no duplicate.':s.check.matches.length>1?'Several available films have this lesson title. They cannot be reliably distinguished here; a matching title does not prove the files are the same.':s.check.matches.length?'Possible match: the lesson title matches an available film title. This does not prove the files are the same.':'No film with this lesson title was found in the available index; a duplicate may still exist.'),
    el('p',null,'This compares the current lesson title with at most 200 indexed, ready lesson films in courses you can access. It does not compare filenames or file contents, and other videos may exist.'),
    s.check.matches.length===1?el('button',{type:'button',disabled:s.busy,onClick:function(){reuse(s.check,s.check.matches[0]);}},'Use existing: '+(s.check.matches[0].title||'Lesson film')+(s.check.matches[0].duration?' · '+duration(s.check.matches[0].duration):'')):null,
    el('button',{type:'button',disabled:s.busy,onClick:function(){uploadNew(s.check);}},'Upload as new'),
    el('span',null,' Creates a separate Bunny video and may incur storage costs. '),
    el('button',{type:'button',disabled:s.busy,onClick:function(){if(decision.current!==s.check||s.check.locked)return;resumeAfterCheck();addLog('Upload cancelled before transfer.');update({check:null,progress:null,error:'',message:'Upload cancelled. The current selection is unchanged.'});}},'Cancel')):null,
   s.recoverable&&!s.check?el('div',{className:'cas-bunny-recover',role:'group','aria-label':'Finished upload'},el('p',null,'Bunny finished processing this upload, but it is not attached to this '+destination+' yet. Saving this '+destination+' is still required.'),el('button',{type:'button',disabled:s.busy,onClick:function(){reuseRecoverable();}},'Use this upload')):null,
   el('input',{type:'file',accept:'video/*',hidden:true,ref:fileInput,onChange:function(e){var f=e.target.files[0],r=e.target.dataset.resume==='yes';e.target.value='';if(courseMode||r)start(f,r,false);else checkDuplicate(f);}}),
   s.library?el('div',{className:'cas-bunny-library'},el('p',null,s.library.length?courseMode?'Choose an approved public highlight:':'Choose a ready film:':courseMode?'No approved public highlights are indexed yet.':'No approved ready films are indexed yet.'),s.library.map(function(j){return el('button',{key:j.id,type:'button',onClick:function(){chooseVideo('use',j).catch(function(e){addLog('Library selection failed: '+formatApiError(e,secretsRef.current),'error');update(isSessionError(e)?{library:null,error:SESSION_EXPIRED}:{error:errorMessage(e)});});}},(j.title||'Lesson film')+(j.duration?' · '+duration(j.duration):''));})):null,
   el('div',{className:'cas-bunny-log'},
    el('div',{className:'cas-bunny-log-bar'},
     el('button',{type:'button',className:'cas-bunny-log-toggle','aria-expanded':logOpen?'true':'false',onClick:function(){setLogOpen(function(v){return !v;});}},(logOpen?'Hide':'Show')+' upload log ('+logEntries.length+')'),
     el('button',{type:'button',className:'cas-bunny-log-copy',disabled:!logEntries.length,onClick:copyLog},copyStatus||'Copy log')
    ),
    logOpen?el('div',{className:'cas-bunny-log-entries',role:'log','aria-live':'off',ref:logBoxRef},
     logEntries.length?logEntries.map(function(entry,idx){return el('div',{key:entry.id||idx,className:'cas-bunny-log-line'+(entry.level==='error'?' is-error':entry.level==='warn'?' is-warn':'')},'['+entry.time+'] '+entry.text);}):el('div',{className:'cas-bunny-log-empty'},'No upload activity recorded yet.')
    ):null
   ));
 }
 var attempts=0;function register(){var lesson=window.Tutor&&Tutor.CourseBuilder&&Tutor.CourseBuilder.Curriculum.Lesson;if(!lesson){if(++attempts<100)setTimeout(register,100);return;}lesson.registerField('bottom_of_sidebar',{name:'_cas_bunny_edit',type:'text',defaultValue:''});lesson.registerContent('bottom_of_sidebar',{component:el(Video)});var basic=Tutor.CourseBuilder.Basic;basic.registerField('after_description',{name:'_cas_bunny_course_edit',type:'text',defaultValue:''});basic.registerField('after_settings',{name:'_cas_bunny_course_cover',type:'image',label:'Course Highlights Video Cover',defaultValue:null,buttonText:'Choose or Upload Cover Image',helpText:cfg?.coverHelp || 'Choose a public image to show before the highlights video plays. This does not change the film or the Course Card Cover. Save the course to apply it.'});basic.registerContent('after_settings',{component:el(Video,{courseMode:true})});}register();
})();
