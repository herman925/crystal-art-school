/* Uses Tutor's supported content/field slots; the named-input bridge is tested against the native save payload. */
(function () {
 'use strict';
 var el=wp.element.createElement, useState=wp.element.useState, useEffect=wp.element.useEffect, useRef=wp.element.useRef;
 var cfg=window.casBunnyEditor;
 var SESSION_EXPIRED='Your session expired or changed. Copy any unsaved changes, reload this page, and try again.';
 function isSessionError(e){return !!(e&&(e.status===401||e.status===403||e.code==='rest_cookie_invalid_nonce'||e.code==='cas_video_forbidden'));}
 function errorMessage(e,fallback){if(isSessionError(e))return SESSION_EXPIRED;return (e&&e.message)||fallback||'The video operation could not be verified.';}
 function api(path,body){return fetch(cfg.root+path,{method:body===undefined?'GET':'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-WP-Nonce':cfg.nonce},body:body===undefined?undefined:JSON.stringify(body)}).then(async function(r){var d=null;try{d=await r.json();}catch(e){d=null;}if(!r.ok){var err=new Error((d&&d.message)||'The video operation could not be verified.');err.status=r.status||0;err.code=(d&&d.code)||'';throw err;}if(d===null){var bad=new Error('The video operation could not be verified.');bad.status=r.status||0;bad.code='';throw bad;}return d;});}
 function input(field){return document.querySelector('input[name="'+field+'"]');}
 function bridge(value,field){var node=input(field);if(!node)throw new Error('Reopen the editor before selecting its video.');Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(node,value);node.dispatchEvent(new Event('input',{bubbles:true}));node.dispatchEvent(new Event('change',{bubbles:true}));}
 function duration(n){return Math.floor(n/60)+':'+String(n%60).padStart(2,'0');}
 function random(){var a=new Uint8Array(16);crypto.getRandomValues(a);return Array.from(a,function(n){return n.toString(16).padStart(2,'0');}).join('');}
 function Video(props){
  var courseMode=!!(props&&props.courseMode),target=courseMode?'course':'lesson',field=courseMode?'_cas_bunny_course_edit':'_cas_bunny_edit',destination=courseMode?'course':'lesson';
  var ctx=useRef(null),active=useRef(null),upload=useRef(null),timer=useRef(null),fileInput=useRef(null),alive=useRef(true),last=useRef(''),generation=useRef(0),decision=useRef(null),autoUse=useRef(true),receiptFailed=useRef(false);
  var publicState=useState(false),publicApproved=publicState[0],setPublicApproved=publicState[1],publicRef=useRef(false);
  var state=useState({message:'Choose a film for this '+destination+'.',busy:false,current:null,candidate:null,recoverable:null,received:false,library:null,error:''}),s=state[0],set=state[1];
  function update(v){if(alive.current)set(function(old){return Object.assign({},old,v);});}
  function title(){var n=document.querySelector(courseMode?'input[name="post_title"]':'input[name="title"]');return n?n.value.trim():'';}
  function pending(id){for(var i=0;i<localStorage.length;i++){var k=localStorage.key(i);if(k.indexOf('cas-bunny-pending:'+cfg.user+':'+cfg.course+':')!==0)continue;try{var v=JSON.parse(localStorage.getItem(k));if(v&&v.id===id)return {key:k,value:v};}catch(e){}}return null;}
  function key(){return 'cas-bunny-pending:'+cfg.user+':'+cfg.course+':'+(courseMode?'highlight':ctx.current&&ctx.current.lesson||0);}
  async function context(){if(ctx.current)return ctx.current;var g=generation.current,data=await api('contexts',{course:cfg.course,lesson:0,target:target});if(!stillHere(g))return null;ctx.current={id:data.id,revision:data.revision,lesson:0};update({current:data.current});return ctx.current;}
  function stillHere(g){var n=input(field),id=n&&n.value&&n.value.split(':')[0];return alive.current&&g===generation.current&&(!id||!ctx.current||id===ctx.current.id);}
  async function select(which,job){if(courseMode&&which==='use'&&!publicRef.current)throw new Error('Confirm the film is approved for the public course preview.');var g=generation.current,c=await context();if(!stillHere(g))return;var d=await api('contexts/'+c.id+'/selection',{selection:which,video:job?job.id:'',public_preview:courseMode&&publicRef.current});if(!stillHere(g))return;if(courseMode&&which!=='use'){publicRef.current=false;setPublicApproved(false);}c.revision=d.revision;last.current=c.id+':'+d.revision;bridge(last.current,field);update({candidate:which==='use'?job:null,library:null,error:'',message:which==='use'?'Ready — preview, then save this '+destination+' to use the film.':which==='remove'?'The film will be removed from this '+destination+' when you save.':'The currently saved film will be kept.'});}
  var UNCONFIRMED='The transfer handoff could not be confirmed. Keep this page open and check status before leaving.';
  function leaving(){return ' Your transfer is recorded as received and you can leave this page. Reopen this lesson and choose “Use this upload” once Bunny has finished processing.';}
  function confirmed(){if(!active.current||!active.current.id)return Promise.resolve(false);return api('uploads/'+active.current.id+'/received',{}).then(function(j){active.current=j;receiptFailed.current=!j.received;update({received:!!j.received,error:j.received?'':UNCONFIRMED});return !!j.received;}).catch(function(e){receiptFailed.current=true;update({received:false,error:isSessionError(e)?SESSION_EXPIRED:UNCONFIRMED});return false;});}
  async function poll(id){
   if(decision.current)return;var g=generation.current;clearTimeout(timer.current);try{var j=await api('uploads/'+id);if(!stillHere(g)||decision.current)return;active.current=j;var checked=' Last checked: '+new Date().toLocaleTimeString()+'.';
    if(j.state==='ready'){var data=pending(id);if(data)localStorage.removeItem(data.key);if(!autoUse.current){update({busy:false,error:'',recoverable:j,message:'Bunny finished processing this upload. Use this upload to attach it, or choose another film.'+checked});return;}await select('use',j);if(!stillHere(g))return;update({busy:false,error:'',message:'Ready — save this '+destination+' to use the film.'+checked});return;}
    if(j.state==='uploading'){update({busy:false,error:'',message:'Transfer not confirmed as complete. Check status again, or resume with the same file.'+checked});return;}
    if(['failed','cancelled','unknown'].indexOf(j.state)>=0){update({busy:false,error:'',message:(j.state==='failed'?'Video processing failed. Ask the administrator for help.':j.state==='cancelled'?'Upload cancelled. The saved video is unchanged.':'Status could not be confirmed. Check again or ask the administrator for help.')+checked});return;}
    update({error:receiptFailed.current?UNCONFIRMED:'',received:!!j.received,message:(j.state==='processing'?'Processing — Bunny is preparing playback'+(typeof j.progress==='number'&&j.progress>0&&j.progress<=100?' ('+j.progress+'%)':'')+'. Check status again later.':'Status could not be confirmed. Check again.')+checked+(j.received?leaving():'')});timer.current=setTimeout(function(){if(stillHere(g)&&!decision.current)poll(id);},5000);
   }catch(e){if(!stillHere(g))return;if(isSessionError(e)){update({busy:false,error:SESSION_EXPIRED,message:'Reload this page to continue.'});return;}update({busy:false,error:'',message:'Status could not be confirmed. Check status again before starting another upload.'});}
  }
  function reuseRecoverable(){var job=s.recoverable;if(!job)return;chooseVideo('use',job).then(function(){update({recoverable:null});}).catch(function(e){update({error:errorMessage(e)});});}
  async function checkDuplicate(file){
   if(!file)return;if(!title()){update({error:'Enter a lesson name first.'});return;}
   clearTimeout(timer.current);decision.current={checking:true};var g=++generation.current, name=title();update({busy:true,checking:true,error:'',library:null,check:null,message:'Checking available lesson films…'});
   try{await context();if(!stillHere(g))return;var rows=await api('library?course='+cfg.course+'&target=lesson');if(!stillHere(g))return;
    var matches=rows.filter(function(j){return (j.title||'').trim().toLocaleLowerCase()===name.toLocaleLowerCase();});
    var check={file:file,matches:matches,name:name,unavailable:false,context:ctx.current&&ctx.current.id,locked:false};decision.current=check;update({busy:false,checking:false,check:check,message:'Check complete. Review your choice before uploading.'});
   }catch(e){if(!stillHere(g))return;if(isSessionError(e)){decision.current=null;update({busy:false,checking:false,check:null,error:SESSION_EXPIRED,message:'Reload this page before uploading.'});return;}var check={file:file,matches:[],name:name,unavailable:true,context:ctx.current&&ctx.current.id,locked:false};decision.current=check;update({busy:false,checking:false,check:check,error:'The available film list could not be checked.',message:'Review your choice before uploading.'});}
  }
  function claim(check){
   if(!check||decision.current!==check||check.locked)return false;
   var n=input(field), token=n&&n.value&&n.value.split(':')[0];
   if((token&&token!==check.context)||title()!==check.name){decision.current=null;++generation.current;update({check:null,error:'The lesson changed. Choose the file again to check.'});return false;}
   check.locked=true;return true;
  }
  async function reuse(check,job){
   if(!claim(check))return;stopPolling();var g=generation.current;update({busy:true,error:''});
   try{await select('use',job);if(stillHere(g)){decision.current=null;update({busy:false,check:null});}}
   catch(e){if(stillHere(g)&&decision.current===check){if(isSessionError(e)){decision.current=null;update({busy:false,check:null,error:SESSION_EXPIRED,message:'Reload this page to continue.'});return;}check.locked=false;update({busy:false,error:errorMessage(e)});}}
  }
  function stopPolling(){++generation.current;clearTimeout(timer.current);}
  function chooseVideo(which,job){stopPolling();return select(which,job);}
  function resumeAfterCheck(){decision.current=null;stopPolling();var j=active.current,g=generation.current;if(j&&j.state==='processing')timer.current=setTimeout(function(){if(stillHere(g)&&!decision.current)poll(j.id);},5000);}
  function uploadNew(check){if(!claim(check))return;decision.current=null;start(check.file,false);}
  async function start(file,resume){
   if(!file)return;if(courseMode&&!publicRef.current){update({error:'Confirm the film is approved for the public course preview.'});return;}if(!title()){update({error:'Enter a '+destination+' name first.'});return;}
   try{var g=++generation.current,c=await context();if(!stillHere(g))return;autoUse.current=true;receiptFailed.current=false;update({busy:true,error:'',candidate:null,recoverable:null,library:null,check:null,message:'Preparing upload…'});
    var saved=resume&&active.current?pending(active.current.id):null;var old=resume?(saved?saved.value:JSON.parse(localStorage.getItem(key())||'null')):null;if(resume&&!old)throw new Error('No matching transfer was found in this browser. Check status or ask the administrator before starting again.');
    if(old&&(old.name!==file.name||old.size!==file.size||old.modified!==file.lastModified))throw new Error('Choose the same original file to resume.');
    var job=old?await api('uploads/'+old.id):await api('uploads',{context:c.id,title:title(),request:random()});if(!stillHere(g))return;active.current=job;
    if(job.state==='ready'){await select('use',job);update({busy:false});return;}
    if(['unknown','failed','cancelled','creating'].indexOf(job.state)>=0)throw new Error('This upload is not available for transfer. Check its status or contact the administrator.');
    localStorage.setItem(key(),JSON.stringify({id:job.id,name:file.name,size:file.size,modified:file.lastModified}));
    var auth=await api('uploads/'+job.id+'/authorisation',{context:c.id});if(!stillHere(g))return;
    upload.current=new tus.Upload(file,{endpoint:auth.endpoint,chunkSize:8*1024*1024,retryDelays:[0,1000,3000,5000,10000],removeFingerprintOnSuccess:true,
     fingerprint:function(){return Promise.resolve('cas-bunny:'+job.id+':'+file.size+':'+file.lastModified);},
     headers:{AuthorizationSignature:auth.signature,AuthorizationExpire:String(auth.expires),LibraryId:auth.library,VideoId:auth.video},metadata:{filetype:file.type||'application/octet-stream',title:title()},
     onProgress:function(done,total){if(g!==generation.current)return;update({message:'Uploading — '+Math.floor(done/total*100)+'%. Keep this tab open.'});},
     onError:function(){if(g!==generation.current)return;update({busy:false,message:'Connection interrupted.',error:'The transfer stopped. Choose the same file with Resume upload, or check status. The saved video is unchanged.'});},
     onSuccess:function(){if(g!==generation.current)return;update({busy:false,message:'File transfer finished. Confirming Bunny received the whole file…'});confirmed().then(function(ok){if(!stillHere(g))return;if(ok)update({busy:false,received:true,error:'',message:'Bunny received the whole file. Processing continues on Bunny’s side.'+leaving()});else if(!s.error)update({busy:false,message:'Processing continues on Bunny’s side. Leave only after the handoff is confirmed — check status.'});if(active.current)poll(active.current.id);});}});
    var previous=await upload.current.findPreviousUploads();if(!stillHere(g))return;if(previous.length)upload.current.resumeFromPreviousUpload(previous[0]);upload.current.start();
   }catch(e){if(isSessionError(e))update({busy:false,check:null,error:SESSION_EXPIRED,message:'Reload this page before uploading.'});else update({busy:false,error:errorMessage(e)});}
  }
  async function cancel(){try{++generation.current;if(upload.current)await upload.current.abort(false);clearTimeout(timer.current);if(active.current)await api('uploads/'+active.current.id+'/cancel',{});var stored=active.current&&pending(active.current.id);if(stored)localStorage.removeItem(stored.key);active.current=null;update({busy:false,candidate:null,error:'',message:'Upload cancelled. The saved video is unchanged.'});}catch(e){update({busy:false,error:errorMessage(e)});}}
  async function library(){try{var g=generation.current;await context();if(!stillHere(g))return;var rows=await api('library?course='+cfg.course+'&target='+target);if(!stillHere(g))return;update({library:rows,error:''});}catch(e){if(isSessionError(e))update({library:null,error:SESSION_EXPIRED});else update({error:errorMessage(e)});}}
  useEffect(function(){
   alive.current=true;var loading='';
   var watch=setInterval(function(){var n=input(field);if(!n||!n.value)return;var a=n.value.split(':');if(!/^[a-f0-9]{32}$/.test(a[0]))return;
    if(!ctx.current||ctx.current.id!==a[0]){
     if(loading===a[0])return;++generation.current;decision.current=null;update({busy:false,checking:false,check:null});loading=a[0];var id=a[0],revision=Number(a[1]||0);if(courseMode&&ctx.current){publicRef.current=false;setPublicApproved(false);}ctx.current={id:id,revision:Number(a[1]||0),lesson:0};last.current=n.value;
     api('contexts/'+id).then(function(d){if(!alive.current||!ctx.current||ctx.current.id!==id)return;ctx.current.lesson=d.lesson||0;if(d.pending)active.current=d.pending;autoUse.current=false;var chosen=revision>0&&revision===d.revision?d.candidate:null;if(courseMode&&chosen){publicRef.current=true;setPublicApproved(true);}update({current:d.current,candidate:chosen||null,recoverable:!d.pending&&!chosen&&d.recoverable?d.recoverable:null,message:chosen?'Ready — preview, then save this '+destination+' to use the film.':d.pending?'An unfinished upload was found. Check status, or resume with the same file.':d.recoverable?'A finished upload was found for this '+destination+'. It is not attached yet — use it, or choose another film.':'Choose a film for this '+destination+'.'});}).catch(function(e){update({error:errorMessage(e)});});
    }else if(last.current&&n.value===ctx.current.id+':0'&&last.current!==n.value){last.current=n.value;++generation.current;decision.current=null;clearTimeout(timer.current);if(upload.current)upload.current.abort(false);update({busy:false,checking:false,check:null,candidate:null,message:'The saved film is unchanged. Choose a video again if needed.'});}
   },150);
   return function(){alive.current=false;++generation.current;clearInterval(watch);clearTimeout(timer.current);if(upload.current)upload.current.abort(false);};
  },[]);
  var candidate=s.candidate,preview=candidate&&candidate.preview||s.current&&s.current.preview;
  return el('section',{className:'cas-bunny-uploader','aria-label':courseMode?'Course Highlights Video':'Lesson video'},
   el('h3',null,courseMode?'Course Highlights Video':'Lesson video'),el('p',null,'Videos upload directly to Bunny. Save this '+destination+' to use a ready film.'),
   courseMode?el('div',{className:'cas-bunny-public-notice'},el('strong',null,'Public preview'),el('p',null,'Visitors can watch this film without buying the course. Use a preview made for public viewing.'),el('label',{className:'cas-bunny-public-confirm'},el('input',{type:'checkbox',checked:publicApproved,disabled:s.busy||!!s.candidate,onChange:function(e){publicRef.current=e.target.checked;setPublicApproved(e.target.checked);}}),'This film is approved for the public course preview.')):null,
   preview?el('iframe',{src:preview,title:courseMode?'Public course highlight preview':'Lesson video preview',allow:'fullscreen;picture-in-picture',allowFullScreen:true,loading:'lazy'}):s.current&&s.current.has_video?el('p',null,'An existing film is saved. It will be kept unless you replace or remove it.'):null,
   candidate&&candidate.duration?el('p',null,'Video duration: '+duration(candidate.duration)):s.current&&s.current.duration?el('p',null,'Saved duration: '+duration(s.current.duration)):null,
   el('p',{role:'status','aria-live':'polite'},s.message),s.error?el('p',{role:'alert',className:'cas-bunny-error'},s.error):null,
   el('div',{className:'cas-bunny-actions',inert:s.check?'':undefined},el('button',{type:'button',disabled:s.busy||(courseMode&&!publicApproved),onClick:function(){fileInput.current.dataset.resume='';fileInput.current.click();}},'Upload video'),el('button',{type:'button',disabled:s.busy||(courseMode&&!publicApproved),onClick:library},'Choose existing'),el('button',{type:'button',disabled:s.busy||(courseMode&&!publicApproved),onClick:function(){fileInput.current.dataset.resume='yes';fileInput.current.click();}},'Resume upload'),
    active.current?el('button',{type:'button',disabled:s.busy,onClick:function(){poll(active.current.id);}},'Check status'):null,(!s.checking&&(s.busy||active.current&&['creating','uploading','processing','failed','unknown'].indexOf(active.current.state)>=0))?el('button',{type:'button',onClick:cancel},'Cancel upload'):null,
    s.current&&s.current.has_video?el('button',{type:'button',disabled:s.busy,onClick:function(){chooseVideo('remove').catch(function(e){update({error:errorMessage(e)});});}},'Remove from '+destination):null,
    candidate?el('button',{type:'button',onClick:function(){chooseVideo('keep').catch(function(e){update({error:errorMessage(e)});});}},'Keep saved video'):null),
   s.checking?el('button',{type:'button',onClick:function(){resumeAfterCheck();update({busy:false,checking:false,error:'',message:'Check cancelled. The current selection is unchanged.'});}},'Cancel check'):null,
   s.check?el('div',{className:'cas-bunny-library',role:'group','aria-label':'Review possible duplicate'},
    el('p',null,s.check.unavailable?'The title check was unavailable; this does not mean there is no duplicate.':s.check.matches.length>1?'Several available films have this lesson title. They cannot be reliably distinguished here; a matching title does not prove the files are the same.':s.check.matches.length?'Possible match: the lesson title matches an available film title. This does not prove the files are the same.':'No film with this lesson title was found in the available index; a duplicate may still exist.'),
    el('p',null,'This compares the current lesson title with at most 200 indexed, ready lesson films in courses you can access. It does not compare filenames or file contents, and other videos may exist.'),
    s.check.matches.length===1?el('button',{type:'button',disabled:s.busy,onClick:function(){reuse(s.check,s.check.matches[0]);}},'Use existing: '+(s.check.matches[0].title||'Lesson film')+(s.check.matches[0].duration?' · '+duration(s.check.matches[0].duration):'')):null,
    el('button',{type:'button',disabled:s.busy,onClick:function(){uploadNew(s.check);}},'Upload as new'),
    el('span',null,' Creates a separate Bunny video and may incur storage costs. '),
    el('button',{type:'button',disabled:s.busy,onClick:function(){if(decision.current!==s.check||s.check.locked)return;resumeAfterCheck();update({check:null,error:'',message:'Upload cancelled. The current selection is unchanged.'});}},'Cancel')):null,
   s.recoverable&&!s.check?el('div',{className:'cas-bunny-recover',role:'group','aria-label':'Finished upload'},el('p',null,'Bunny finished processing this upload, but it is not attached to this '+destination+' yet. Saving this '+destination+' is still required.'),el('button',{type:'button',disabled:s.busy,onClick:function(){reuseRecoverable();}},'Use this upload')):null,
   el('input',{type:'file',accept:'video/*',hidden:true,ref:fileInput,onChange:function(e){var f=e.target.files[0],r=e.target.dataset.resume==='yes';e.target.value='';if(courseMode||r)start(f,r);else checkDuplicate(f);}}),
   s.library?el('div',{className:'cas-bunny-library'},el('p',null,s.library.length?courseMode?'Choose an approved public highlight:':'Choose a ready film:':courseMode?'No approved public highlights are indexed yet.':'No approved ready films are indexed yet.'),s.library.map(function(j){return el('button',{key:j.id,type:'button',onClick:function(){chooseVideo('use',j).catch(function(e){update(isSessionError(e)?{library:null,error:SESSION_EXPIRED}:{error:errorMessage(e)});});}},(j.title||'Lesson film')+(j.duration?' · '+duration(j.duration):''));})):null);
 }
 var attempts=0;function register(){var lesson=window.Tutor&&Tutor.CourseBuilder&&Tutor.CourseBuilder.Curriculum.Lesson;if(!lesson){if(++attempts<100)setTimeout(register,100);return;}lesson.registerField('bottom_of_sidebar',{name:'_cas_bunny_edit',type:'text',defaultValue:''});lesson.registerContent('bottom_of_sidebar',{component:el(Video)});var basic=Tutor.CourseBuilder.Basic;basic.registerField('after_description',{name:'_cas_bunny_course_edit',type:'text',defaultValue:''});basic.registerField('after_settings',{name:'_cas_bunny_course_cover',type:'image',label:'Course Highlights Video Cover',defaultValue:null,buttonText:'Choose or Upload Cover Image',helpText:cfg?.coverHelp || 'Choose a public image to show before the highlights video plays. This does not change the film or the Course Card Cover. Save the course to apply it.'});basic.registerContent('after_settings',{component:el(Video,{courseMode:true})});}register();
})();
